<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosOnlineCodCloseController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $range = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        if ($range['to'] < $range['from']) {
            throw ValidationException::withMessages(['to' => 'The end date cannot be before the start date.']);
        }
        $start = Carbon::parse($range['from'], 'Asia/Karachi')->startOfDay();
        $end = Carbon::parse($range['to'], 'Asia/Karachi')->startOfDay()->addDay();
        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['to' => 'Choose a date range of at most 366 days.']);
        }

        $days = [];
        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $days[$day->toDateString()] = array_fill_keys(['collected_minor', 'received_minor', 'fee_minor', 'tax_minor', 'refunded_minor'], 0);
        }
        $first = $start->utc()->toDateTimeString();
        $last = $end->utc()->toDateTimeString();
        $query = DB::table('store_order_resolutions')->whereIn('kind', ['collection', 'settlement', 'refund'])
            ->where('created_at', '<', $last);
        $maxId = $query->max('id') ?? 0;
        $opening = 0;

        foreach ($query->where('id', '<=', $maxId)->select(['id', 'kind', 'payload', 'created_at'])->lazyById(1000) as $entry) {
            $body = json_decode($entry->payload, true, flags: JSON_THROW_ON_ERROR);
            $change = match ($entry->kind) {
                'collection' => ['collected_minor' => (int) $body['collected_minor']],
                'settlement' => ['received_minor' => (int) $body['cash_minor'], 'fee_minor' => (int) $body['fee_minor'], 'tax_minor' => (int) $body['tax_minor']],
                'refund' => ['refunded_minor' => (int) $body['refund_minor']],
            };
            if ($entry->created_at < $first) {
                $opening += ($change['collected_minor'] ?? 0) - ($change['received_minor'] ?? 0)
                    - ($change['fee_minor'] ?? 0) - ($change['tax_minor'] ?? 0);
                continue;
            }
            $date = Carbon::parse($entry->created_at, 'UTC')->setTimezone('Asia/Karachi')->toDateString();
            foreach ($change as $key => $value) {
                $days[$date][$key] += $value;
            }
        }

        $rows = [];
        $balance = $opening;
        $totals = array_fill_keys(['collected_minor', 'received_minor', 'fee_minor', 'tax_minor', 'refunded_minor'], 0);
        foreach ($days as $date => $day) {
            foreach ($day as $key => $value) {
                $totals[$key] += $value;
            }
            $balance += $day['collected_minor'] - $day['received_minor'] - $day['fee_minor'] - $day['tax_minor'];
            $rows[] = ['date' => $date] + $day + ['closing_due_minor' => $balance];
        }

        return response()->json(['from' => $range['from'], 'to' => $range['to'], 'opening_due_minor' => $opening,
            'closing_due_minor' => $balance, 'totals' => $totals, 'days' => $rows])->header('Cache-Control', 'private, no-store');
    }
}
