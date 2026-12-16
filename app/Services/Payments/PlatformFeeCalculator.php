<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentTransactionException;

class PlatformFeeCalculator
{
    /** @return array{version: string, enabled: bool, rate_basis_points: ?int, commission_minor: int, landlord_minor: int} */
    public function calculate(mixed $gross, mixed $enabled, mixed $rate = null, mixed $mode = 'percentage_of_rent'): array
    {
        if (! is_int($gross) || $gross < 1 || ! is_bool($enabled)) {
            throw new PaymentTransactionException('invalid_fee_configuration');
        }
        $basisPoints = null;
        if ($enabled) {
            if ($mode !== 'percentage_of_rent' || ! is_string($rate) || ! preg_match('/\A([0-9]{1,3})(?:\.([0-9]{1,2}))?\z/', $rate, $parts)) {
                throw new PaymentTransactionException('invalid_fee_rate');
            }
            $basisPoints = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
            if ($basisPoints > 10000) {
                throw new PaymentTransactionException('invalid_fee_rate');
            }
        }
        $bps = $basisPoints ?? 0;
        // Quotient/remainder arithmetic avoids overflow; half-up rounding to one sen.
        $commission = intdiv($gross, 10000) * $bps + intdiv(($gross % 10000) * $bps + 5000, 10000);

        return ['version' => 'rent-allocation-v1', 'enabled' => $enabled, 'rate_basis_points' => $basisPoints,
            'commission_minor' => $commission, 'landlord_minor' => $gross - $commission];
    }
}
