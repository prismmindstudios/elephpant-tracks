<?php

namespace App;

use DateTimeImmutable;
use DateTimeZone;

final class PhotoMetadata
{
    public function __construct(private LocalTimeZones $timeZones, private EmbeddedMetadata $metadata = new EmbeddedMetadata())
    {
    }

    public function read(string $path): array
    {
        [$tags, $xmp, $comment] = $this->metadata->read($path);
        $gps = $tags['GPS'] ?? [];
        $lat = $this->coordinate($gps['GPSLatitude'] ?? null, $gps['GPSLatitudeRef'] ?? null, true);
        $lng = $this->coordinate($gps['GPSLongitude'] ?? null, $gps['GPSLongitudeRef'] ?? null, false);
        if ($lat === null || $lng === null) {
            $lat = $this->xmpCoordinate($xmp['lat'] ?? '', true);
            $lng = $this->xmpCoordinate($xmp['lng'] ?? '', false);
        }
        if ($lat === null || $lng === null) {
            $lat = $lng = null;
        }
        $exif = $tags['EXIF'] ?? [];
        $local = $exif['DateTimeOriginal'] ?? null;
        // Some ext-exif builds expose this EXIF 2.31 tag by number.
        $offset = $exif['OffsetTimeOriginal'] ?? $exif['UndefinedTag:0x9011'] ?? null;
        $gpsTime = $this->gpsTime($gps);
        if ($gpsTime === null && isset($xmp['gpsTime'])
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?)(?:Z|\+00:00)$/D', $xmp['gpsTime'], $m)) {
            $gpsTime = "$m[1]:$m[2]:$m[3] $m[4]Z";
        }
        return [
            'lat' => $lat, 'lng' => $lng,
            ...$this->resolveTime(is_string($local) ? $local : null, is_string($offset) ? $offset : null, $gpsTime, $lat, $lng),
            'comment' => $comment,
        ];
    }

    private function number(mixed $value): ?float
    {
        if (is_numeric($value)) return is_finite((float) $value) ? (float) $value : null;
        if (is_string($value) && preg_match('~^(\d+)/(\d+)$~D', $value, $m) && (float) $m[2] > 0) {
            return (float) $m[1] / (float) $m[2];
        }
        return null;
    }

    private function coordinate(mixed $parts, mixed $ref, bool $latitude): ?float
    {
        if (!is_array($parts) || count($parts) !== 3 || !in_array($ref, $latitude ? ['N', 'S'] : ['E', 'W'], true)) return null;
        [$degrees, $minutes, $seconds] = array_map($this->number(...), array_values($parts));
        if ($degrees === null || $minutes === null || $seconds === null || min($degrees, $minutes, $seconds) < 0
            || $minutes >= 60 || $seconds >= 60) return null;
        $value = $degrees + $minutes / 60 + $seconds / 3600;
        if ($value > ($latitude ? 90 : 180)) return null;
        return in_array($ref, ['S', 'W'], true) ? -$value : $value;
    }

    private function xmpCoordinate(string $value, bool $latitude): ?float
    {
        if (!preg_match('/^(\d{1,3}),(\d+(?:\.\d+)?)(?:,(\d+(?:\.\d+)?))?([NSEW])$/iD', $value, $m)) return null;
        return $this->coordinate([$m[1], $m[2], $m[3] === '' ? 0 : $m[3]], strtoupper($m[4]), $latitude);
    }

    private function gpsTime(array $gps): ?string
    {
        $date = $gps['GPSDateStamp'] ?? null;
        $parts = $gps['GPSTimeStamp'] ?? null;
        if (!is_string($date) || !is_array($parts) || count($parts) !== 3) return null;
        [$h, $m, $s] = array_map($this->number(...), array_values($parts));
        if ($h === null || $m === null || $s === null || min($h, $m, $s) < 0 || $h >= 24 || $m >= 60 || $s >= 60) return null;
        $midnight = $this->parse('Y:m:d', $date, new DateTimeZone('UTC'));
        if ($midnight === null) return null;
        $micros = (int) round(($h * 3600 + $m * 60 + $s) * 1000000);
        $instant = $midnight->modify("+$micros microseconds");
        return $instant->format($micros % 1000000 ? 'Y:m:d H:i:s.u\Z' : 'Y:m:d H:i:s\Z');
    }

    public function resolveTime(?string $local, ?string $offset, ?string $gpsTime, ?float $lat, ?float $lng): array
    {
        $utc = new DateTimeZone('UTC');
        $wall = $local !== null ? $this->parse('Y:m:d H:i:s', $local, $utc) : null;
        $date = null;
        $zoneId = null;
        $source = 'unresolved';
        $issue = $wall === null ? 'missing_capture_time' : 'timezone_unavailable';

        if ($wall !== null && $offset !== null && preg_match('/^[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00)$/D', $offset)) {
            $date = $this->parse('Y:m:d H:i:sP', $local.$offset, $utc);
            if ($date !== null) {
                $source = 'exif_offset';
            }
        }

        if ($date === null && $gpsTime !== null) {
            $date = $this->parse('Y:m:d H:i:s\Z', $gpsTime, $utc)
                ?? $this->parse('Y:m:d H:i:s.u\Z', $gpsTime, $utc);
            if ($date !== null) {
                $source = 'gps_utc';
            }
        }

        if ($date === null && $wall !== null && $lat !== null && $lng !== null) {
            $zoneId = $this->timeZones->at($lat, $lng);
            if ($zoneId !== null) {
                [$date, $issue] = $this->resolveWallClock($wall, new DateTimeZone($zoneId));
                if ($date !== null) {
                    $source = 'location_inferred';
                }
            }
        }

        return [
            'capturedLocal' => $local,
            'exifOffset' => $offset,
            'gpsDateTime' => $gpsTime,
            'timeZone' => $zoneId,
            'capturedAt' => $date?->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'timeSource' => $source,
            'timeIssue' => $date === null ? $issue : null,
        ];
    }

    private function resolveWallClock(DateTimeImmutable $wall, DateTimeZone $zone): array
    {
        $wallSeconds = $wall->getTimestamp();
        $window = 2 * 86400;
        $transitions = $zone->getTransitions($wallSeconds - $window, $wallSeconds + $window);
        $offsets = $transitions ? array_unique(array_column($transitions, 'offset')) : [$zone->getOffset($wall)];
        $candidates = [];
        foreach ($offsets as $seconds) {
            $candidate = $wall->setTimestamp($wallSeconds - $seconds)->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i:s') === $wall->format('Y-m-d H:i:s')) {
                $candidates[] = $candidate;
            }
        }

        return match (count($candidates)) {
            0 => [null, 'skipped_local_time'],
            1 => [$candidates[0], null],
            default => [null, 'ambiguous_local_time'],
        };
    }

    private function parse(string $format, string $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (strlen($value) > 64 || str_contains($value, "\0")) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $zone);
        $errors = DateTimeImmutable::getLastErrors();

        return $date && $errors === false ? $date : null;
    }
}
