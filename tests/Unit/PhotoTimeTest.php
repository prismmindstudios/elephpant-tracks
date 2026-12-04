<?php

namespace Tests\Unit;

use App\LocalTimeZones;
use App\PhotoMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhotoTimeTest extends TestCase
{
    #[DataProvider('times')]
    public function test_capture_time_priority_and_dst(array $input, array $expected): void
    {
        $directory = storage_path('app/timezones');
        mkdir($directory, 0700, true);
        $box = [-123, 30, -110, 50];
        $ring = [[-123, 30], [-110, 30], [-110, 50], [-123, 50], [-123, 30]];
        file_put_contents($directory.'/index.json', json_encode([['America/Los_Angeles', '0.json', $box]]));
        file_put_contents($directory.'/0.json', json_encode([[$box, [$ring]]]));

        $result = (new PhotoMetadata(new LocalTimeZones()))->resolveTime(...$input);

        self::assertSame($input[0], $result['capturedLocal']);
        self::assertSame($expected, [$result['capturedAt'], $result['timeSource'], $result['timeIssue']]);
    }

    public static function times(): array
    {
        return [
            'recorded half-hour offset wins over conflicting GPS UTC' => [
                ['2026:07:14 14:30:00', '+05:30', '2026:07:14 08:00:00Z', 34.1, -118.3],
                ['2026-07-14T09:00:00.000000Z', 'exif_offset', null],
            ],
            'UTC date rolls over at a negative offset' => [
                ['2026:11:14 21:30:00', '-03:00', null, null, null],
                ['2026-11-15T00:30:00.000000Z', 'exif_offset', null],
            ],
            'GPS UTC supports fractional seconds and wins over inference' => [
                ['2026:06:12 14:30:00', null, '2026:06:12 21:30:00.125Z', 34.1, -118.3],
                ['2026-06-12T21:30:00.125000Z', 'gps_utc', null],
            ],
            'offline inference' => [
                ['2026:06:12 14:30:00', null, null, 34.1, -118.3],
                ['2026-06-12T21:30:00.000000Z', 'location_inferred', null],
            ],
            'fall-back repeated hour' => [
                ['2026:11:01 01:30:00', null, null, 34.1, -118.3],
                [null, 'unresolved', 'ambiguous_local_time'],
            ],
            'spring-forward skipped hour' => [
                ['2026:03:08 02:30:00', null, null, 34.1, -118.3],
                [null, 'unresolved', 'skipped_local_time'],
            ],
            'invalid capture date' => [
                ['2026:02:30 02:30:00', '+00:00', null, null, null],
                [null, 'unresolved', 'missing_capture_time'],
            ],
            'GPS alone supplies no time' => [
                [null, null, null, 34.1, -118.3],
                [null, 'unresolved', 'missing_capture_time'],
            ],
            'capture time without zone' => [
                ['2026:06:12 14:30:00', null, null, null, null],
                [null, 'unresolved', 'timezone_unavailable'],
            ],
        ];
    }
}
