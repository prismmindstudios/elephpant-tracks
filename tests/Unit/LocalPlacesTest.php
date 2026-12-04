<?php

namespace Tests\Unit;

use App\LocalPlaces;
use Tests\TestCase;

final class LocalPlacesTest extends TestCase
{
    public function test_nearby_city_labels_and_remote_coordinates(): void
    {
        $places = new LocalPlaces();
        self::assertStringContainsString('NY USA', $places->nearby(40.6892, -74.0445) ?? '');
        self::assertStringContainsString('Australia', $places->nearby(-33.856667, 151.215221) ?? '');
        self::assertNull($places->nearby(0, 0));
    }
}
