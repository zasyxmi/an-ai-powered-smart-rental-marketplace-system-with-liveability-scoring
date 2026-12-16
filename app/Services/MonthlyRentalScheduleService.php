<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MonthlyRentalScheduleService
{
    /** Full monthly charges; inclusive periods anchored to the original start, with no-overflow anniversaries. */
    public function build(array $terms): array
    {
        $data = Validator::make($terms, ['start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'], 'duration_months' => ['required', 'integer', 'between:1,120'], 'monthly_rent' => ['required', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/'], 'payment_due_day' => ['required', 'integer', 'between:1,31'], 'first_payment_due_date' => ['required', 'date_format:Y-m-d']])->validate();
        $price = (new RentalPricingService)->calculate('fixed', $data['monthly_rent'], 1, $data['duration_months']);
        $start = CarbonImmutable::parse($data['start_date']);
        $day = (int) $data['payment_due_day'];
        $due = $this->due($start, $day);
        if ($due->lt($start)) {
            $due = $this->due($start->startOfMonth()->addMonth(), $day);
        }
        if ($data['first_payment_due_date'] !== $due->toDateString()) {
            throw ValidationException::withMessages(['first_payment_due_date' => 'First due date must be '.$due->toDateString().' (the first selected due day on or after tenancy start).']);
        }
        $amount = $price['monthly_rent'];
        $rows = [];
        for ($i = 0; $i < (int) $data['duration_months']; $i++) {
            $rows[] = ['billing_sequence' => $i + 1, 'period_start' => $start->addMonthsNoOverflow($i)->toDateString(), 'period_end' => $start->addMonthsNoOverflow($i + 1)->subDay()->toDateString(), 'due_date' => $this->due($due->startOfMonth()->addMonths($i), $day)->toDateString(), 'amount_due' => $amount, 'currency' => 'MYR', 'status' => 'scheduled', 'paid_at' => null];
        }

        return ['start_date' => $start->toDateString(), 'end_date' => $start->addMonthsNoOverflow((int) $data['duration_months'])->subDay()->toDateString(), 'duration_months' => (int) $data['duration_months'], 'monthly_rent' => $amount, 'payment_due_day' => $day, 'first_payment_due_date' => $due->toDateString(), 'total_contractual_rent' => $price['total_contractual_rent'], 'currency' => 'MYR', 'payment_frequency' => 'monthly', 'schedule' => $rows];
    }

    private function due(CarbonImmutable $month, int $day): CarbonImmutable
    {
        return $month->startOfMonth()->day(min($day, $month->daysInMonth));
    }
}
