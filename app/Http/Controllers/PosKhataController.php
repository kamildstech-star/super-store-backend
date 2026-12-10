<?php

namespace App\Http\Controllers;

use App\Models\PosCustomer;
use App\Services\PosCashDrawer;
use App\Services\PosKhata;
use App\Services\PosListing;
use App\Services\PosReportRange;
use App\Services\PosStoreProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosKhataController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        PosStoreProfile::requireKhata();
        $filters = PosListing::filters($request);
        $customers = PosCustomer::withTrashed()->select(['id', 'name', 'phone', 'deleted_at'])
            ->selectSub(DB::table('pos_khata_entries')->whereColumn('customer_id', 'pos_customers.id')
                ->selectRaw('COALESCE(SUM(amount_minor), 0)'), 'balance_minor')
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereExists(
                DB::table('pos_khata_entries')->selectRaw('1')->whereColumn('customer_id', 'pos_customers.id')
            ));
        if ($term = trim($filters['q'] ?? '')) {
            $customers->where(fn ($q) => PosListing::whereContains($q, ['name', 'phone'], $term));
        }
        $page = $customers->orderByDesc('balance_minor')->orderBy('name')->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 15))->through(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'phone' => $c->phone,
                'archived' => $c->trashed(), 'balance_minor' => (string) $c->balance_minor,
            ]);

        return $this->response($page->toArray());
    }

    public function show(Request $request, int $customer): JsonResponse
    {
        PosStoreProfile::requireKhata();
        $pages = $request->validate([
            'bill_page' => ['sometimes', 'integer', 'between:1,1000000'],
            'entry_page' => ['sometimes', 'integer', 'between:1,1000000'],
        ]);
        return $this->response(DB::transaction(fn () => $this->detail(PosCustomer::withTrashed()->findOrFail($customer), $pages)));
    }

    public function statement(Request $request, int $customer): JsonResponse
    {
        PosStoreProfile::requireKhata();
        $request->merge(['period' => 'custom']);
        $range = PosReportRange::fromRequest($request);
        $generatedAt = CarbonImmutable::now('UTC');
        $today = $generatedAt->setTimezone($range->end->getTimezone())->startOfDay();
        if ($range->end->greaterThan($today)) {
            throw ValidationException::withMessages(['to' => 'Choose an end date no later than today (PKT).']);
        }

        $maxEntries = 1000;
        $base = DB::table('pos_khata_entries')->where('customer_id', $customer);
        $before = fn ($cutoff) => (clone $base)->where('created_at', '<', $cutoff)
            ->where('created_at', '<=', $generatedAt)->selectRaw('COALESCE(SUM(amount_minor), 0)');
        $events = (clone $base)->where('created_at', '>=', $range->utcStart())
            ->where('created_at', '<', $range->utcEnd())->where('created_at', '<=', $generatedAt)
            ->select(['id', 'customer_id', 'kind', 'created_at', 'amount_minor', 'refund_id', 'reference', 'reverses_id'])
            ->orderBy('created_at')->orderBy('id')->limit($maxEntries + 1);

        // One read snapshot for the two balances and every included posting, even at READ COMMITTED.
        $rows = DB::table('pos_customers as c')->where('c.id', $customer)
            ->leftJoinSub($events, 'e', 'e.customer_id', '=', 'c.id')
            ->select(['c.name as customer_name', 'e.id', 'e.kind', 'e.created_at',
                'e.amount_minor', 'e.refund_id', 'e.reference', 'e.reverses_id'])
            ->selectSub($before($range->utcStart()), 'opening_minor')
            ->selectSub($before($range->utcEnd()), 'closing_minor')
            ->orderBy('e.created_at')->orderBy('e.id')->get();
        abort_if($rows->isEmpty(), 404);
        if ($rows->count() > $maxEntries) {
            throw ValidationException::withMessages(['to' => 'This statement has more than 1,000 entries. Choose a shorter date range.']);
        }
        $first = $rows->first();

        return $this->response([
            'customer' => ['id' => $customer, 'name' => $first->customer_name],
            'range' => $range->data(),
            'generated_at' => $generatedAt->toAtomString(),
            'includes_today' => $range->end->equalTo($today),
            'opening_minor' => (string) $first->opening_minor,
            'closing_minor' => (string) $first->closing_minor,
            'entries' => $rows->filter(fn ($e) => $e->id !== null)->values()->map(fn ($e) => [
                'id' => (int) $e->id,
                'kind' => $e->kind,
                'posted_at' => CarbonImmutable::parse($e->created_at, 'UTC')->toAtomString(),
                'amount_minor' => (string) $e->amount_minor,
                'reference' => match ($e->kind) {
                    'sale' => $e->reference ?? 'KH-'.$e->id,
                    'return', 'refund' => $e->refund_id ? 'RF-'.str_pad((string) $e->refund_id, 3, '0', STR_PAD_LEFT) : 'KH-'.$e->id,
                    default => 'KH-'.$e->id,
                },
                'reverses_id' => $e->reverses_id === null ? null : (int) $e->reverses_id,
            ])->all(),
        ]);
    }

    public function status(Request $request, int $customer, string $uuid): JsonResponse
    {
        $entry = $this->entries()->where('e.request_id', strtolower($uuid))
            ->where('e.user_id', $request->user()->id)->where('e.customer_id', $customer)->first();
        return $this->response(['entry' => $entry ? $this->entry($entry) : null]);
    }

    public function store(Request $request, int $customer): JsonResponse
    {
        $body = $request->validate([
            'kind' => ['required', 'in:opening,collection,reversal'],
            'amount_minor' => ['required_unless:kind,reversal', 'prohibited_if:kind,reversal', 'integer', 'between:1,'.PosCashDrawer::MAX_CASH],
            'reference' => ['required_if:kind,opening', 'nullable', 'string', 'max:120'],
            'due_date' => ['prohibited_unless:kind,opening', 'nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:9999-12-31'],
            'reason' => ['required_if:kind,reversal', 'nullable', 'string', 'max:160'],
            'entry_id' => ['required_if:kind,reversal', 'prohibited_unless:kind,reversal', 'integer', 'min:1'],
            'cash_session_id' => ['nullable', 'integer', 'min:1'],
            'request_id' => ['required', 'uuid'],
        ]);
        $kind = $body['kind'];
        $uuid = strtolower($body['request_id']);
        $amount = isset($body['amount_minor']) ? (int) $body['amount_minor'] : null;
        $target = isset($body['entry_id']) ? (int) $body['entry_id'] : null;
        $session = isset($body['cash_session_id']) ? (int) $body['cash_session_id'] : null;
        $reference = $body['reference'] ?? null;
        $due = $body['due_date'] ?? null;
        $reason = $body['reason'] ?? null;
        $fingerprint = hash('sha256', json_encode([$customer, $kind, $amount, $target, $session, $reference, $due, $reason], JSON_THROW_ON_ERROR));
        $user = $request->user();

        return DB::transaction(function () use ($customer, $user, $kind, $uuid, $amount, $target, $session, $reference, $due, $reason, $fingerprint) {
            $drawer = PosCashDrawer::lock();
            $record = PosCustomer::withTrashed()->lockForUpdate()->findOrFail($customer);
            if ($prior = $this->entries()->where('e.request_id', $uuid)->first()) {
                abort_unless((int) $prior->user_id === $user->id && hash_equals($prior->fingerprint, $fingerprint), 409,
                    'This Khata reference was already used with different details.');
                return $this->response($this->detail($record) + ['entry' => $this->entry($prior)]);
            }

            PosStoreProfile::requireKhata(true);
            $cashSession = null;
            $original = null;
            $delta = $amount;
            $allocations = [];
            if ($kind === 'opening') {
                abort_if($record->trashed(), 422, 'Reactivate the customer before recording an opening balance.');
            } elseif ($kind === 'collection') {
                $cashSession = $this->requireCashShift($drawer, $session);
                $delta = -$amount;
            } else {
                $original = DB::table('pos_khata_entries')->where('customer_id', $customer)
                    ->whereIn('kind', ['collection', 'opening'])->find($target);
                abort_unless($original, 422, 'Only collections and opening balances can be reversed here.');
                abort_if(DB::table('pos_khata_entries')->where('reverses_id', $target)->exists(), 409, 'This entry is already reversed.');
                $allocations = PosKhata::reversal($customer, $original);
                $delta = -(int) $original->amount_minor;
                if ($original->kind === 'collection') {
                    $cashSession = $this->requireCashShift($drawer, $session);
                    PosCashDrawer::requireAvailableCash($cashSession, $delta);
                }
            }

            $id = PosKhata::entry($customer, $user, $kind, $delta, [
                'reference' => $reference, 'reason' => $reason, 'request_id' => $uuid,
                'fingerprint' => $fingerprint, 'reverses_id' => $target, 'cash_session_id' => $cashSession,
            ]);
            if ($kind === 'opening') {
                PosKhata::bill($customer, $id, $amount, $due);
            } elseif ($kind === 'collection') {
                PosKhata::collect($id, $customer, $amount);
            } else {
                foreach ($allocations as $bill => $allocation) {
                    PosKhata::allocate($id, $bill, $allocation);
                }
            }
            if ($reference === null) {
                DB::table('pos_khata_entries')->where('id', $id)->update(['reference' => 'KH-'.$id]);
            }
            if ($cashSession !== null) {
                $in = $kind === 'collection';
                DB::table('pos_cash_movements')->insert([
                    'session_id' => $cashSession, 'user_id' => $user->id, 'actor' => $user->name,
                    'request_id' => (string) Str::uuid(), 'kind' => $in ? 'in' : 'out',
                    'amount_minor' => abs($delta), 'posted_at' => now(),
                    'reason' => $in ? 'Khata collection KH-'.$id : 'Khata payment reversal KH-'.$id.' (entry KH-'.$target.')',
                ]);
                PosCashDrawer::add($cashSession, $in ? 'cash_in_minor' : 'cash_out_minor', abs($delta));
            }

            return $this->response($this->detail($record) + ['entry' => $this->entry(DB::table('pos_khata_entries')->find($id))], 201);
        }, 3);
    }

    private function requireCashShift(object $drawer, ?int $session): int
    {
        if ($session === null || (int) $drawer->active_session_id !== $session) {
            throw ValidationException::withMessages(['cash_session_id' => 'Open or refresh the cash drawer before recording cash.']);
        }
        return $session;
    }

    private function detail(PosCustomer $customer, array $pages = []): array
    {
        $bills = PosKhata::bills($customer->id)->orderByDesc('b.id')->paginate(20, ['*'], 'bill_page', $pages['bill_page'] ?? 1);
        $entries = $this->entries()->where('e.customer_id', $customer->id)->orderByDesc('e.id')->paginate(20, ['*'], 'entry_page', $pages['entry_page'] ?? 1);
        return [
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone, 'archived' => $customer->trashed()],
            'balance_minor' => (string) DB::table('pos_khata_entries')->where('customer_id', $customer->id)->sum('amount_minor'),
            'bills' => $bills->through(fn ($b) => [
                'id' => (int) $b->id, 'order_id' => $b->order_id === null ? null : (int) $b->order_id,
                'reference' => $b->reference, 'amount_minor' => (string) $b->amount_minor,
                'outstanding_minor' => (string) $b->outstanding_minor, 'due_date' => $b->due_date,
                'created_at' => CarbonImmutable::parse($b->created_at, 'UTC')->toAtomString(),
            ])->items(),
            'entries' => $entries->through($this->entry(...))->items(),
            'bill_page' => $bills->currentPage(), 'bill_last_page' => $bills->lastPage(),
            'entry_page' => $entries->currentPage(), 'entry_last_page' => $entries->lastPage(),
        ];
    }

    private function entries(): \Illuminate\Database\Query\Builder
    {
        return DB::table('pos_khata_entries as e')
            ->leftJoin('pos_khata_entries as reversal', 'reversal.reverses_id', '=', 'e.id')
            ->select('e.*', 'reversal.id as reversed_by');
    }

    private function entry(object $entry): array
    {
        return [
            'id' => (int) $entry->id, 'kind' => $entry->kind, 'amount_minor' => (string) $entry->amount_minor,
            'reference' => $entry->reference, 'reason' => $entry->reason,
            'reverses_id' => $entry->reverses_id === null ? null : (int) $entry->reverses_id,
            'reversed_by' => isset($entry->reversed_by) ? (int) $entry->reversed_by : null,
            'cash_session_id' => $entry->cash_session_id === null ? null : (int) $entry->cash_session_id,
            'created_at' => CarbonImmutable::parse($entry->created_at, 'UTC')->toAtomString(),
            'reversible' => in_array($entry->kind, ['opening', 'collection'], true) && empty($entry->reversed_by),
        ];
    }

    private function response(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
