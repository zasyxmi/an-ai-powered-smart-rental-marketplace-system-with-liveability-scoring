<?php

namespace App\Services\Payments;

use InvalidArgumentException;

class MoneyConverter
{
    /** Zero is allowed for conversion; future payable bills must separately require a positive amount. */
    public function toMinor(mixed $amount, string $currency = 'MYR'): int
    {
        $this->currency($currency);
        if (! is_string($amount) || strlen($amount) > 32 || preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $amount) !== 1) {
            throw new InvalidArgumentException('Provide a non-negative MYR decimal with at most two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');
        $digits = ltrim($whole.str_pad($fraction, 2, '0'), '0');
        $digits = $digits === '' ? '0' : $digits;
        $maximum = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            throw new InvalidArgumentException('The monetary value exceeds the supported integer range.');
        }

        return (int) $digits;
    }

    public function toMajor(mixed $amount, string $currency = 'MYR'): string
    {
        $this->currency($currency);
        if (! is_int($amount) || $amount < 0) {
            throw new InvalidArgumentException('Minor currency units must be non-negative.');
        }

        return intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    private function currency(string $currency): void
    {
        if (strtoupper($currency) !== 'MYR') {
            throw new InvalidArgumentException('Only MYR is supported.');
        }
    }
}
