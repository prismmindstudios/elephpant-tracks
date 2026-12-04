<?php

namespace App;

final class LocalPlaces
{
    private ?array $citiesByLatitude = null;

    public function nearby(float $lat, float $lng): ?string
    {
        if ($this->citiesByLatitude === null) {
            $path = resource_path('data/cities5000.json');
            $this->citiesByLatitude = is_readable($path)
                ? (json_decode(file_get_contents($path), true) ?? [])
                : [];
        }

        // Compare haversine terms directly. An arc of 20 km is under one latitude degree.
        $closest = sin(20 / 6371 / 2) ** 2;
        $label = null;
        $band = (int) floor($lat);
        $latRadians = deg2rad($lat);
        for ($index = $band - 1; $index <= $band + 1; $index++) {
            foreach ($this->citiesByLatitude[$index] ?? [] as [$cityLat, $cityLng, $cityLabel]) {
                $distance = sin(deg2rad($cityLat - $lat) / 2) ** 2
                    + cos($latRadians) * cos(deg2rad($cityLat))
                    * sin(deg2rad($cityLng - $lng) / 2) ** 2;
                if ($distance < $closest) {
                    $closest = $distance;
                    $label = $cityLabel;
                }
            }
        }

        return $label === null ? null : 'Near '.$label;
    }
}
