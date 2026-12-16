<?php

namespace Tests\Unit;

use App\Services\Payments\MoneyConverter;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyConverterTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_exact_conversion_and_round_trip(string $major, int $minor, string $normalized): void
    {
        $money = new MoneyConverter;
        $this->assertSame($minor, $money->toMinor($major));
        $this->assertSame($normalized, $money->toMajor($minor));
    }

    public static function amounts(): array
    {
        return [['180.00', 18000, '180.00'], ['230.00', 23000, '230.00'], ['360.50', 36050, '360.50'],
            ['0.10', 10, '0.10'], ['0.01', 1, '0.01'], ['0', 0, '0.00'], ['0001.2', 120, '1.20']];
    }

    #[DataProvider('invalidAmounts')]
    public function test_invalid_or_overflowing_amounts_are_rejected(mixed $amount, string $currency): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MoneyConverter)->toMinor($amount, $currency);
    }

    public static function invalidAmounts(): array
    {
        return [['-1.00', 'MYR'], ['1.001', 'MYR'], ['1e2', 'MYR'], ['1,000', 'MYR'], [' 1.00', 'MYR'],
            ['1.', 'MYR'], ['', 'MYR'], ['NaN', 'MYR'], ['1.00', 'USD'], [0.1, 'MYR'], [null, 'MYR'],
            ['99999999999999999999999999999999', 'MYR']];
    }

    public function test_integer_boundary_is_checked_before_casting(): void
    {
        $money = new MoneyConverter;
        $maximum = $money->toMajor(PHP_INT_MAX);
        $this->assertSame(PHP_INT_MAX, $money->toMinor($maximum));
        $this->expectException(InvalidArgumentException::class);
        [$whole, $fraction] = explode('.', $maximum);
        $money->toMinor($whole.'.'.str_pad((string) ((int) $fraction + 1), 2, '0', STR_PAD_LEFT));
    }

    public function test_negative_minor_units_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MoneyConverter)->toMajor(-1);
    }
}
