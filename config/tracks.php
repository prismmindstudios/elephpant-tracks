<?php

return [
    'max_photos' => 20,
    'photo_types' => ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP'],
    'maps_key' => env('GOOGLE_MAPS_KEY'),
    'map_id' => env('GOOGLE_MAPS_MAP_ID'),
];
