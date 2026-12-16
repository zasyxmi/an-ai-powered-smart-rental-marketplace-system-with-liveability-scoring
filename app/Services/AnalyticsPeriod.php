<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnalyticsPeriod
{
    public const PRESETS = ['today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'month' => 'This month', 'last_month' => 'Last month', '3m' => 'Last 3 months', '6m' => 'Last 6 months', 'year' => 'This year', 'all' => 'All time', 'custom' => 'Custom range'];

    private function __construct(public string $preset, public ?CarbonImmutable $start, public CarbonImmutable $end, public CarbonImmutable $now) {}

    public static function fromRequest(Request $request): self
    {
        $filters = $request->validate([
            'period' => ['nullable', 'string', Rule::in(array_keys(self::PRESETS))],
            'from' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $now = CarbonImmutable::now('Asia/Kuala_Lumpur');
        $preset = $filters['period'] ?? '30d';
        [$start, $end] = match ($preset) {
            'today' => [$now->startOfDay(), $now],
            '7d' => [$now->subDays(6)->startOfDay(), $now],
            'month' => [$now->startOfMonth(), $now],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->startOfMonth()->subDay()->endOfDay()],
            '3m' => [$now->subMonthsNoOverflow(2)->startOfMonth(), $now],
            '6m' => [$now->subMonthsNoOverflow(5)->startOfMonth(), $now],
            'year' => [$now->startOfYear(), $now],
            'all' => [null, $now],
            'custom' => [CarbonImmutable::parse($filters['from'], $now->timezone), CarbonImmutable::parse($filters['to'], $now->timezone)->endOfDay()],
            default => [$now->subDays(29)->startOfDay(), $now],
        };
        if ($end->toDateString() > $now->toDateString() || ($start && ($start > $now || $start->diffInDays($end) > 3660))) {
            throw ValidationException::withMessages(['from' => 'Choose dates up to today and a range of at most ten years.']);
        }

        return new self($preset, $start, $end->min($now), $now);
    }

    public function previous(): ?self
    {
        if (! $this->start) {
            return null;
        }

        $seconds = $this->end->getTimestamp() - $this->start->getTimestamp() + 1;

        return new self($this->preset, $this->start->subSeconds($seconds), $this->start->subSecond(), $this->now);
    }

    public function apply(Builder $query, string $column): Builder
    {
        return $query->when($this->start, fn (Builder $builder, CarbonImmutable $start) => $builder->where($column, '>=', $start->utc()))
            ->where($column, '<=', $this->end->utc());
    }

    public function label(): string
    {
        return ($this->start?->toDateString() ?? 'All recorded dates').' to '.$this->end->toDateString().' (MYT)';
    }

    public function filters(): array
    {
        return ['period' => $this->preset] + ($this->preset === 'custom' ? ['from' => $this->start->toDateString(), 'to' => $this->end->toDateString()] : []);
    }
}
