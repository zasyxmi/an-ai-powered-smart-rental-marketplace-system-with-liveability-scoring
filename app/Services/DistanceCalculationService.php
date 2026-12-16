<?php

namespace App\Services;

class DistanceCalculationService
{
    private const EARTH_RADIUS_METERS = 6371008.8;

    public function calculate(mixed $originLatitude, mixed $originLongitude, mixed $destinationLatitude, mixed $destinationLongitude): ?float
    {
        if (! $this->validCoordinates($originLatitude, $originLongitude) || ! $this->validCoordinates($destinationLatitude, $destinationLongitude)) {
            return null;
        }

        $latitudeDelta = deg2rad((float) $destinationLatitude - (float) $originLatitude);
        $longitudeDelta = deg2rad((float) $destinationLongitude - (float) $originLongitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad((float) $originLatitude)) * cos(deg2rad((float) $destinationLatitude)) * sin($longitudeDelta / 2) ** 2;
        $a = max(0.0, min(1.0, $a));

        return round(self::EARTH_RADIUS_METERS * 2 * atan2(sqrt($a), sqrt(1 - $a)), 2);
    }

    public function validCoordinates(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude) && is_numeric($longitude)
            && is_finite((float) $latitude) && is_finite((float) $longitude)
            && (float) $latitude >= -90 && (float) $latitude <= 90
            && (float) $longitude >= -180 && (float) $longitude <= 180;
    }
}
