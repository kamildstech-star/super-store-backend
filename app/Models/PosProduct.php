<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosProduct extends Model
{
    protected $fillable = [
        'sku', 'internal_code', 'barcode', 'supplier_id', 'category_id', 'unit_id', 'name', 'price_minor', 'retail_price_minor', 'image_path', 'is_active',
        'online_published', 'online_description', 'sort_order', 'art_shape', 'art_ink', 'art_tone', 'art_label',
    ];

    protected $hidden = ['image_path'];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): ?string
    {
        $path = $this->attributes['image_path'] ?? null;

        return $path && $this->exists ? route('pos.product-image', [
            'product' => $this->getKey(), 'filename' => basename($path),
        ], false) : null;
    }

    public function sellableStockMilli(): int
    {
        return max(0, $this->stock_milli - (int) $this->reserved_milli);
    }

    public function isOnlineSellableUnit(): bool
    {
        return $this->online_published && $this->is_active && $this->unit?->quantity_precision === 0;
    }

    protected function casts(): array
    {
        return ['online_published' => 'boolean', 'reserved_milli' => 'integer', 'price_minor' => 'integer', 'retail_price_minor' => 'integer', 'is_active' => 'boolean', 'stock_milli' => 'integer', 'stock_value_minor' => 'integer', 'cost_revision' => 'integer', 'low_stock_milli' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(PosCategory::class, 'category_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(PosSupplier::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(PosUnit::class, 'unit_id');
    }
}
