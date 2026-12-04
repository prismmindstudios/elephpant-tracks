<?php

namespace App;

final class LocalTimeZones
{
    private ?array $index = null;

    public function at(float $lat, float $lng): ?string
    {
        $directory = storage_path('app/timezones');
        if ($this->index === null) {
            if (!is_readable("$directory/index.json")) {
                return null;
            }
            $this->index = json_decode(file_get_contents("$directory/index.json"), true, flags: JSON_THROW_ON_ERROR);
        }

        $matches = [];
        foreach ($this->index as [$zone, $filename, $box]) {
            if (!$this->within($lng, $lat, $box)) {
                continue;
            }
            $polygons = json_decode(file_get_contents("$directory/$filename"), true, flags: JSON_THROW_ON_ERROR);
            foreach ($polygons as [$polygonBox, $rings]) {
                if (!$this->within($lng, $lat, $polygonBox) || !$this->inRing($lng, $lat, $rings[0])) {
                    continue;
                }
                foreach (array_slice($rings, 1) as $hole) {
                    if ($this->inRing($lng, $lat, $hole)) {
                        continue 2;
                    }
                }
                $matches[$zone] = true;
                break;
            }
        }

        return count($matches) === 1 ? array_key_first($matches) : null;
    }

    private function within(float $x, float $y, array $box): bool
    {
        return $x >= $box[0] && $x <= $box[2] && $y >= $box[1] && $y <= $box[3];
    }

    private function inRing(float $x, float $y, array $ring): bool
    {
        $inside = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if (($yi > $y) !== ($yj > $y) && $x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi) {
                $inside = !$inside;
            }
        }

        return $inside;
    }
}
