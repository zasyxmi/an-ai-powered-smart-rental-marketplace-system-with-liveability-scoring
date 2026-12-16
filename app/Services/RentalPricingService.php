<?php

namespace App\Services;

use App\Models\RentalApplication;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RentalPricingService
{
    public const MONTHLY_SQL = "monthly_rent * CASE WHEN pricing_type = 'per_pax' THEN ? ELSE 1 END";

    public function calculate(string $type, mixed $base, mixed $occupants, mixed $duration): array
    {
        Validator::make(['type' => $type, 'base' => $base, 'occupants' => $occupants, 'duration' => $duration], ['type' => ['required', Rule::in(['fixed', 'per_pax'])], 'base' => ['required', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/'], 'occupants' => ['required', 'integer', 'between:1,1000'], 'duration' => ['required', 'integer', 'between:1,120']])->validate();
        [$whole,$fraction] = array_pad(explode('.', (string) $base), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $monthly = $cents * ($type === 'per_pax' ? (int) $occupants : 1);
        if ($cents < 1 || $monthly > 9999999999) {
            throw ValidationException::withMessages(['monthly_rent' => 'Calculated monthly rental must be between MYR 0.01 and 99,999,999.99.']);
        }

        return ['pricing_type' => $type, 'base_amount' => $this->money($cents), 'occupants' => (int) $occupants, 'duration_months' => (int) $duration, 'monthly_rent' => $this->money($monthly), 'total_contractual_rent' => $this->money($monthly * (int) $duration)];
    }

    public function application(RentalApplication $application): array
    {
        return $application->pricing_snapshot ?? $this->calculate('fixed', $application->property->monthly_rent, $application->requested_slots, $application->duration_months);
    }

    private function money(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
