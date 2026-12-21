<?php

namespace App\Http\Controllers;

use App\Models\PosProduct;
use App\Models\PosPurchaseReceipt;
use App\Models\PosStockMovement;
use App\Models\PosSupplierCorrection;
use App\Models\PosSupplierPayment;
use App\Models\User;
use App\Services\PosCashDrawer;
use App\Services\PosInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosSupplierCorrectionController extends Controller
{
    public function receipt(Request $request, int $receipt): JsonResponse
    {
        $data = $this->validated($request, false);
        $actor = $request->user();

        return DB::transaction(function () use ($data, $actor, $receipt): JsonResponse {
            $saved = PosPurchaseReceipt::lockForUpdate()->findOrFail($receipt);
            if ($past = $this->replay($saved, $actor, $data, null)) {
                return $past;
            }
            abort_if($saved->reversed_at !== null, 409, 'This purchase receipt has already been reversed.');
            abort_unless($saved->payment_tracking, 409, 'Reconcile historical payments before reversing this receipt.');
            abort_if((int) $saved->paid_minor !== 0, 409, 'Reverse or reconcile the posted payments first. Reversing a receipt never moves cash.');

            $lines = $saved->lines()->get();
            abort_if($lines->isEmpty(), 409, 'This receipt has no posted stock lines.');
            $products = PosProduct::with('unit')->whereIn('id', $lines->pluck('product_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $originals = PosStockMovement::where('purchase_receipt_id', $receipt)->where('type', 'receipt')
                ->lockForUpdate()->get()->groupBy('product_id');

            foreach ($lines as $line) {
                $product = $products->get($line->product_id);
                $moves = $originals->get($line->product_id);
                $original = $moves?->first();
                if (!$product || $product->unit->code !== $line->unit || $moves?->count() !== 1
                    || $original->delta_milli !== $line->quantity_milli || $original->cost_minor !== $line->total_minor) {
                    throw ValidationException::withMessages(['lines' => "The original stock entry or unit for {$line->name} could not be verified."]);
                }
                PosInventory::reversePurchase($product, $original, $actor, $data['reason']);
            }
            $entry = $this->record($saved, $actor, $data, null, $saved->total_minor, null);
            $saved->forceFill(['reversed_at' => $entry->posted_at])->save();

            return $this->result($entry, 201);
        }, 3);
    }

    public function payment(Request $request, int $receipt, int $payment): JsonResponse
    {
        // Source is immutable. Read it before the transaction to preserve drawer -> receipt lock order.
        $original = PosSupplierPayment::where('receipt_id', $receipt)->findOrFail($payment);
        $drawerPayment = $original->source === 'drawer';
        $data = $this->validated($request, $drawerPayment);
        $actor = $request->user();

        return DB::transaction(function () use ($data, $actor, $receipt, $original, $drawerPayment): JsonResponse {
            $drawer = $drawerPayment ? PosCashDrawer::lock() : null;
            $saved = PosPurchaseReceipt::lockForUpdate()->findOrFail($receipt);
            if ($past = $this->replay($saved, $actor, $data, $original->id)) {
                return $past;
            }
            abort_if($saved->reversed_at !== null || !$saved->payment_tracking, 409, 'This receipt cannot take corrections to payments.');
            abort_if($original->reversal()->exists(), 409, 'This supplier payment has already been reversed.');
            $amount = $original->amount_minor;
            abort_if($amount <= 0 || $amount > $saved->paid_minor, 409, 'This entry does not have a posted payment balance to reverse.');
            $movement = null;
            if ($drawerPayment) {
                $session = PosCashDrawer::requireSession($drawer, $data['cash_session_id']);
                $movement = DB::table('pos_cash_movements')->insertGetId([
                    'session_id' => $session, 'user_id' => $actor->id, 'actor' => $actor->name,
                    'request_id' => (string) Str::uuid(), 'kind' => 'in', 'amount_minor' => $amount,
                    'reason' => 'Supplier payment reversal · PR-'.str_pad((string) $receipt, 4, '0', STR_PAD_LEFT).' · payment #'.$original->id,
                    'posted_at' => now(),
                ]);
                PosCashDrawer::add($session, 'cash_in_minor', $amount);
            }
            $entry = $this->record($saved, $actor, $data, $original->id, $amount, $movement);
            $saved->forceFill(['paid_minor' => $saved->paid_minor - $amount])->save();

            return $this->result($entry, 201);
        }, 3);
    }

    private function validated(Request $request, bool $drawerPayment): array
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'max:160'],
            'confirmed' => ['required', 'accepted'],
            'cash_session_id' => $drawerPayment ? ['required', 'integer', 'min:1'] : ['prohibited'],
        ]);

        return [
            'request_id' => strtolower($data['request_id']),
            'reason' => trim($data['reason']),
            'cash_session_id' => $drawerPayment ? (int) $data['cash_session_id'] : null,
        ];
    }

    private function replay(PosPurchaseReceipt $receipt, User $actor, array $data, ?int $paymentId): ?JsonResponse
    {
        $prior = PosSupplierCorrection::where('receipt_id', $receipt->id)->where('request_id', $data['request_id'])->first();
        if (!$prior) {
            return null;
        }
        abort_unless((int) $prior->user_id === $actor->id && $prior->payment_id === $paymentId
            && $prior->reason === $data['reason'] && $prior->cash_session_id === $data['cash_session_id'], 409,
            'This correction reference belongs to a different submission.');

        return $this->result($prior, 200);
    }

    private function record(PosPurchaseReceipt $receipt, User $actor, array $data, ?int $paymentId, int $amount, ?int $movement): PosSupplierCorrection
    {
        $entry = new PosSupplierCorrection;
        $entry->forceFill($data + [
            'receipt_id' => $receipt->id, 'payment_id' => $paymentId, 'user_id' => $actor->id,
            'actor' => $actor->name, 'amount_minor' => $amount, 'cash_movement_id' => $movement, 'posted_at' => now(),
        ])->save();

        return $entry;
    }

    private function result(PosSupplierCorrection $correction, int $status): JsonResponse
    {
        return response()->json($correction, $status)->header('Cache-Control', 'no-store');
    }
}
