<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireHuman;
use App\PhotoMetadata;
use App\TrailStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TrailUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession([RequireHuman::SESSION_KEY => true]);
    }

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGNsYGhgYGBgYmBgYGBgAAAMKgEEhS+DLgAAAABJRU5ErkJggg==';

    public function test_upload_rejects_disguised_files_excess_files_and_private_guest_trails(): void
    {
        $fake = UploadedFile::fake()->createWithContent('looks-like.jpg', 'plain text');
        $this->postJson('/trails', ['photos' => [$fake]])
            ->assertUnprocessable()->assertJsonValidationErrors('photos.0');

        $photos = array_map(fn ($index) => UploadedFile::fake()->create("$index.png", 1), range(1, 21));
        $this->postJson('/trails', ['photos' => $photos])
            ->assertUnprocessable()->assertJsonValidationErrors('photos');

        $this->postJson('/trails', ['visibility' => 'private', 'photos' => [$fake]])->assertForbidden();
    }

    #[DataProvider('metadataCases')]
    public function test_real_upload_uses_image_bytes_and_preserves_metadata(?string $fixture, string $mime, array $expected): void
    {
        $path = $this->testStorage.'/source';
        if ($fixture === null) {
            file_put_contents($path, base64_decode(self::PNG, true));
        } else {
            copy(__DIR__.'/../Fixtures/'.$fixture, $path);
        }

        $originalHash = hash_file('sha256', $path);
        $file = new UploadedFile($path, 'renamed.txt', 'text/plain', null, true);
        $response = $this->postJson('/trails', ['photos' => [$file]])->assertCreated();
        $url = $response->json('url');
        self::assertMatchesRegularExpression('#^/trails/[A-Za-z0-9]{6}$#D', $url);
        $photo = app(TrailStorage::class)->read(basename($url))['photos'][0];
        self::assertSame($mime, $photo['mime']);
        self::assertSame('renamed.txt', $photo['name']);
        foreach ($expected as $key => $value) {
            if (is_float($value)) {
                self::assertEqualsWithDelta($value, $photo[$key], 1e-9, $key);
            } else {
                self::assertSame($value, $photo[$key], $key);
            }
        }
        if (str_contains($photo['comment'] ?? '', '<b>')) {
            $this->get($url)->assertOk()->assertDontSee('<b>First</b>', false);
        }
        $original = $this->get($url.'/photos/0')->assertOk()->assertHeader('Content-Type', $mime);
        self::assertSame($originalHash, hash_file('sha256', $original->baseResponse->getFile()->getPathname()));
        foreach (['small', 'map'] as $kind) {
            $preview = $this->get($url.'/photos/0/preview/'.$kind)->assertOk()->assertHeader('Content-Type', 'image/webp');
            $previewFile = $preview->baseResponse->getFile()->getPathname();
            $metadata = app(PhotoMetadata::class)->read($previewFile);
            foreach (['lat', 'lng', 'capturedAt', 'comment'] as $tag) {
                self::assertNull($metadata[$tag], $tag);
            }
            self::assertEmpty((new \Imagick($previewFile))->getImageProfiles());
        }
    }

    public function test_oversized_header_dimensions_are_rejected_before_decoding(): void
    {
        $valid = base64_decode(self::PNG, true);
        foreach ([[12001, 1], [8000, 7000]] as [$width, $height]) {
            $header = 'IHDR'.pack('NN', $width, $height).substr($valid, 24, 5);
            $bytes = substr($valid, 0, 12).$header.pack('N', crc32($header)).substr($valid, 33);
            $file = UploadedFile::fake()->createWithContent('large.png', $bytes);
            $this->postJson('/trails', ['photos' => [$file]])->assertUnprocessable()
                ->assertJsonValidationErrors('photos.0')->assertSee('48 megapixel');
        }
        self::assertDirectoryDoesNotExist(storage_path('app/trails'));
    }

    public function test_a_damaged_second_image_rolls_back_the_entire_batch(): void
    {
        $valid = base64_decode(self::PNG, true);
        $files = [
            UploadedFile::fake()->createWithContent('good.png', $valid),
            UploadedFile::fake()->createWithContent('incomplete.png', substr($valid, 0, 33)),
        ];
        $this->postJson('/trails', ['photos' => $files])->assertUnprocessable()->assertJsonValidationErrors('photos.1');
        self::assertSame([], glob(storage_path('app/trails/*')));
    }

    public function test_exif_orientation_is_applied_before_profiles_are_stripped(): void
    {
        $path = $this->testStorage.'/rotated.jpg';
        copy(__DIR__.'/../Fixtures/rotated.jpg', $path);
        $file = new UploadedFile($path, 'rotated.jpg', 'image/jpeg', null, true);
        $url = $this->postJson('/trails', ['photos' => [$file]])->assertCreated()->json('url');
        $preview = $this->get($url.'/photos/0/preview/map')->assertOk()->baseResponse->getFile();
        $size = getimagesize($preview->getPathname());
        self::assertSame([140, 280], [$size[0], $size[1]]);
    }

    public static function metadataCases(): array
    {
        return [
            'PNG, GPS and time with no caption' => ['gps-time.png', 'image/png',
                ['lat' => 44.85, 'lng' => -93.24, 'capturedAt' => '2026-06-28T19:30:00.000000Z', 'comment' => null]],
            'PNG, time and caption only' => ['time-caption.png', 'image/png',
                ['lat' => null, 'lng' => null, 'capturedAt' => '2026-11-09T20:15:00.000000Z', 'comment' => 'We are not sure where this was taken...']],
            'PNG, duplicate EXIF and XMP captions' => ['captions.png', 'image/png',
                ['lat' => null, 'lng' => null, 'capturedAt' => null, 'comment' => "<b>First</b>\nSecond"]],
            'WebP, southern latitude and fractional GPS UTC' => ['gps-utc.webp', 'image/webp',
                ['lat' => -33.875, 'lng' => 151.215, 'capturedAt' => '2026-10-08T23:59:45.250000Z', 'timeSource' => 'gps_utc', 'comment' => 'Night walk']],
            'JPEG, EXIF, COM, XMP and IPTC' => ['rotated.jpg', 'image/jpeg',
                ['lat' => 44.85, 'lng' => -93.24, 'capturedAt' => '2026-06-28T19:30:00.000000Z',
                 'comment' => "First\nScene\nJPEG comment\nSecond\nPress caption\nHeadline\nAfter dark"]],
            'PNG without metadata' => [null, 'image/png', ['lat' => null, 'lng' => null, 'capturedAt' => null, 'comment' => null]],
        ];
    }
}
