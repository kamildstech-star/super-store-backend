<?php

namespace App\Http\Controllers;

use App\Models\PosPurchaseReceipt;
use App\Models\PosSupplier;
use App\Models\PosSupplierPayment;
use App\Services\PosCashDrawer;
use App\Services\PosListing;
use App\Services\PosOrderNumber;
use App\Services\PosSupplierPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosSupplierPaymentController extends Controller
{
    public function index(Request $request, int $receipt): JsonResponse
    {
        PosPurchaseReceipt::findOrFail($receipt);

        return PosListing::response(PosSupplierPayment::with('reversal')->where('receipt_id', $receipt)->orderByDesc('id'), PosListing::filters($request))
            ->header('Cache-Control', 'no-store');
    }

    public function supplier(Request $request, int $supplier): JsonResponse
    {
        $record = PosSupplier::findOrFail($supplier);
        $receipts = PosPurchaseReceipt::where('supplier_id', $supplier);
        $tracked = (clone $receipts)->where('payment_tracking', true)->whereNull('reversed_at');
        $summary = $tracked->selectRaw('COUNT(*) AS receipt_count, SUM(total_minor) AS total_minor, SUM(paid_minor) AS paid_minor, SUM(total_minor - paid_minor) AS balance_minor')->first();
        $response = PosListing::response(PosSupplierPayment::with('reversal')->whereIn('receipt_id', $receipts->select('id'))->orderByDesc('id'), PosListing::filters($request));

        return response()->json([
            'supplier' => $record->only(['id', 'name']),
            'summary' => [
                'tracked_receipts' => (int) $summary->receipt_count,
                'untracked_receipts' => PosPurchaseReceipt::where('supplier_id', $supplier)->where('payment_tracking', false)->whereNull('reversed_at')->count(),
                'total_minor' => (string) ($summary->getRawOriginal('total_minor') ?? '0'),
                'paid_minor' => (string) ($summary->getRawOriginal('paid_minor') ?? '0'),
                'balance_minor' => (string) ($summary->getRawOriginal('balance_minor') ?? '0'),
            ],
        ] + $response->getData(true))->header('Cache-Control', 'no-store');
    }

    public function reconcile(Request $request, int $receipt): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'paid_minor' => ['required', 'integer', 'between:0,'.PosCashDrawer::MAX_CASH],
            'evidence_as_of' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(PosOrderNumber::TIMEZONE)->toDateString()],
            'evidence_reference' => ['required', 'string', 'max:160'],
            'confirmed' => ['required', 'accepted'],
            'source' => ['prohibited'],
            'cash_session_id' => ['prohibited'],
            'cash_movement_id' => ['prohibited'],
        ]);
        $key = strtolower($data['request_id']);
        $actor = $request->user();
        $historical = [
            'source' => 'historical',
            'amount_minor' => (int) $data['paid_minor'],
            'evidence_as_of' => $data['evidence_as_of'],
            'note' => $data['evidence_reference'],
        ];

        // Serialize with installment writes and competing reconciliations via the receipt lock.
        // Never lock, write to, or reopen a cash shift for a historical record.
        return DB::transaction(function () use ($receipt, $historical, $key, $actor): JsonResponse {
            $saved = PosPurchaseReceipt::lockForUpdate()->findOrFail($receipt);
            $payments = PosSupplierPayment::where('receipt_id', $receipt);
            $past = (clone $payments)->where('request_id', $key)->first();
            if ($past) {
                abort_unless((int) $past->user_id === $actor->id && $past->only(array_keys($historical)) === $historical, 409,
                    'This supplier entry reference belongs to a different submission.');

                return response()->json($past);
            }

            abort_if($saved->reversed_at !== null || $saved->payment_tracking || $saved->paid_minor !== 0 || $payments->exists(), 409,
                'This receipt already has payment tracking. Reload it before entering anything else.');

            if ($historical['evidence_as_of'] < $saved->created_at->timezone(PosOrderNumber::TIMEZONE)->toDateString()) {
                throw ValidationException::withMessages(['evidence_as_of' => 'The evidence date cannot be earlier than the receipt posting date (Pakistan time).']);
            }
            if ($historical['amount_minor'] > $saved->total_minor) {
                throw ValidationException::withMessages(['paid_minor' => 'Verified historical payments cannot exceed the receipt total.']);
            }

            $entry = new PosSupplierPayment;
            $entry->forceFill($historical + [
                'receipt_id' => $saved->id, 'user_id' => $actor->id, 'actor' => $actor->name,
                'request_id' => $key, 'posted_at' => now(), 'cash_session_id' => null, 'cash_movement_id' => null,
            ])->save();
            $saved->forceFill(['payment_tracking' => true, 'paid_minor' => $historical['amount_minor']])->save();

            return response()->json($entry, 201);
        }, 3);
    }

    public function store(Request $request, int $receipt): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'amount_minor' => ['required', 'integer', 'between:1,'.PosCashDrawer::MAX_CASH],
            'source' => ['required', 'in:external,drawer'],
        ] + PosSupplierPayments::rules());
        $payment = PosSupplierPayments::normalize($data);
        $key = strtolower($data['request_id']);
        $actor = $request->user();

        return DB::transaction(function () use ($receipt, $payment, $key, $actor): JsonResponse {
            $drawer = $payment['source'] === 'drawer' ? PosCashDrawer::lock() : null;
            $saved = PosPurchaseReceipt::lockForUpdate()->findOrFail($receipt);
            $past = PosSupplierPayment::where('receipt_id', $receipt)->where('request_id', $key)->first();
            if ($past) {
                abort_unless((int) $past->user_id === $actor->id && $past->only(array_keys($payment)) === $payment, 409,
                    'This supplier payment reference belongs to a different submission.');

                return response()->json($past);
            }

            return response()->json(PosSupplierPayments::record($saved, $actor, $key, $payment, $drawer), 201);
        }, 3);
    }
}
