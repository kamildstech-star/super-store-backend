<?php

namespace App\Http\Controllers;

use App\Models\PosProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class StorefrontCatalogController extends Controller
{
    private function published(): Builder
    {
        return PosProduct::query()->where('online_published', true)->where('is_active', true)
            ->whereHas('unit', fn (Builder $unit) => $unit->where('quantity_precision', 0));
    }

    public function index(): JsonResponse
    {
        $products = $this->published()->with(['category:id,name', 'unit:id,name,quantity_precision'])
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'category_id', 'unit_id', 'name', 'online_description', 'price_minor', 'stock_milli', 'reserved_milli', 'image_path'])
            ->map(fn (PosProduct $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'category' => $product->category->name,
                'unit' => $product->unit->name,
                'description' => $product->online_description ?? '',
                'price_minor' => $product->price_minor,
                'available' => $product->sellableStockMilli() >= 1000,
                'image_url' => $this->imageKey($product) === null ? null : '/api/store/images/'.$this->imageKey($product),
            ]);

        return response()->json(['products' => $products])->header('Cache-Control', 'no-store');
    }

    private function imageKey(PosProduct $product): ?string
    {
        if (! function_exists('imagejpeg') || ! preg_match('~^pos-product-images/[A-Za-z0-9]{40}\.(?:jpe?g|png|webp)$~D', $product->image_path ?? '')) {
            return null;
        }

        return $product->id.'-'.substr(hash('sha256', $product->image_path), 0, 32).'.jpg';
    }

    public function image(string $key): Response
    {
        [$id] = explode('-', $key, 2);
        $product = $this->published()->select(['id', 'image_path'])->findOrFail((int) $id);
        abort_unless($this->imageKey($product) === $key, 404);
        $path = $product->image_path;
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path) && $disk->size($path) <= 2097152, 404);
        $source = $disk->get($path);
        $info = is_string($source) ? @getimagesizefromstring($source) : false;
        abort_unless($info && $info[0] > 0 && $info[1] > 0 && max($info[0], $info[1]) <= 4096, 404);
        $image = @imagecreatefromstring($source);
        abort_unless($image, 404);
        $ratio = min(1, 640 / max($info[0], $info[1]));
        $w = max(1, (int) round($info[0] * $ratio));
        $h = max(1, (int) round($info[1] * $ratio));
        $thumb = imagecreatetruecolor($w, $h);
        abort_unless($thumb, 503);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 251, 246, 238));
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start();
        try {
            $success = imagejpeg($thumb, null, 82);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        abort_unless($success && $bytes, 503);

        // Serve a re-encoded thumbnail, not a private POS file or its metadata.
        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // Reuse storefront publication and sellable-stock rules even for out-of-stock saved items.
    public function wishlistProducts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->published()->whereIn('id', $ids)->with(['category:id,name', 'unit:id,name,quantity_precision'])
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'category_id', 'unit_id', 'name', 'online_description', 'price_minor', 'stock_milli', 'reserved_milli', 'image_path'])
            ->map(function (PosProduct $product): array {
                $image = $this->imageKey($product);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'category' => $product->category->name,
                    'unit' => $product->unit->name,
                    'description' => $product->online_description ?? '',
                    'price_minor' => $product->price_minor,
                    'available' => $product->sellableStockMilli() >= 1000,
                    'image_url' => $image === null ? null : '/api/store/images/'.$image,
                ];
            })->all();
    }
}
