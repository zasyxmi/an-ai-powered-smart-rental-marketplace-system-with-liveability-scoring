<?php

namespace Tests\Unit;

use App\Services\DistanceCalculationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DistanceCalculationServiceTest extends TestCase
{
    public static function knownDistances(): array
    {
        return ['one degree equator' => [0, 0, 0, 1, 111195.08],
            'small meridian distance' => [3.0724, 101.4884, 3.0734, 101.4884, 111.20],
            'same location' => [0, 0, 0, 0, 0.0],
            'antimeridian' => [0, 179.9, 0, -179.9, 22239.02],
            'antipodal' => [0, 0, 0, 180, 20015114.44]];
    }

    #[DataProvider('knownDistances')]
    public function test_calculates_known_distances(float $originLatitude, float $originLongitude, float $latitude, float $longitude, float $expected): void
    {
        $distance = (new DistanceCalculationService)->calculate($originLatitude, $originLongitude, $latitude, $longitude);

        $this->assertEqualsWithDelta($expected, $distance, 0.01);
    }

    public static function invalidCoordinates(): array
    {
        return ['missing origin' => [null, 0, 0, 0], 'missing destination' => [0, 0, null, 0],
            'partial destination' => [0, 0, 0, null], 'latitude range' => [0, 0, 91, 0],
            'longitude range' => [0, 0, 0, -181], 'invalid origin' => [-91, 0, 0, 0],
            'text' => [0, 0, 'invalid', 0], 'empty string' => ['', 0, 0, 0],
            'boolean' => [false, 0, 0, 0], 'array' => [0, 0, [], 0],
            'infinity' => [0, 0, INF, 0], 'NaN' => [NAN, 0, 0, 0]];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_returns_null_for_unknown_or_invalid_coordinates(mixed $originLatitude, mixed $originLongitude, mixed $latitude, mixed $longitude): void
    {
        $this->assertNull((new DistanceCalculationService)->calculate($originLatitude, $originLongitude, $latitude, $longitude));
    }

    public function test_accepts_decimal_strings_and_is_symmetric(): void
    {
        $service = new DistanceCalculationService;

        $this->assertSame(111195.08, $service->calculate('0', '0', '0', '1'));
        $this->assertSame($service->calculate(3, 101, 4, 102), $service->calculate(4, 102, 3, 101));
    }
}
