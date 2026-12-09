<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PosReportRange
{
    private function __construct(public readonly CarbonImmutable $start, public readonly CarbonImmutable $end) {}

    public static function fromRequest(Request $request): self
    {
        $dates = $request->validate([
            'period' => ['sometimes', 'in:today,yesterday,custom'],
            'from' => ['required_if:period,custom', 'prohibited_unless:period,custom', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'prohibited_unless:period,custom', 'date_format:Y-m-d'],
        ]);
        $zone = PosOrderNumber::TIMEZONE;
        $today = CarbonImmutable::today($zone);
        $period = $dates['period'] ?? 'today';
        $start = match ($period) {
            'custom' => CarbonImmutable::createFromFormat('!Y-m-d', $dates['from'], $zone),
            'yesterday' => $today->subDay(),
            default => $today,
        };
        $end = $period === 'custom' ? CarbonImmutable::createFromFormat('!Y-m-d', $dates['to'], $zone) : $start;
        if ($end->lessThan($start)) {
            throw ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }
        if ($end->greaterThan($start->addDays(365))) {
            throw ValidationException::withMessages(['to' => 'Choose a range of 366 days or less.']);
        }

        return new self($start, $end);
    }

    public function utcStart(): CarbonImmutable
    {
        return $this->start->utc();
    }

    public function utcEnd(): CarbonImmutable
    {
        return $this->end->addDay()->utc();
    }

    public function data(): array
    {
        return ['from' => $this->start->toDateString(), 'to' => $this->end->toDateString(), 'timezone' => PosOrderNumber::TIMEZONE];
    }
}
