<?php

namespace Tests\Unit;

use App\PhotoPreviews;
use Imagick;
use ImagickPixel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhotoPreviewsTest extends TestCase
{
    #[DataProvider('pictures')]
    public function test_previews_fit_both_boxes_and_leave_the_source_intact(
        string $format, int $width, int $height, array $map, array $small
    ): void {
        $path = $this->testStorage.'/original.image';
        $image = new Imagick();
        $image->newImage($width, $height, new ImagickPixel($format === 'PNG' ? 'transparent' : 'lightblue'), $format);
        $image->setImageProperty('comment', 'Only in the original');
        $image->writeImage($path);
        $image->clear();
        $hash = hash_file('sha256', $path);
        $previews = new PhotoPreviews();
        $previews->generate($path, $previews->inspect($path), $this->testStorage, 0);
        self::assertSame($hash, hash_file('sha256', $path));
        foreach (['map' => $map, 'small' => $small] as $kind => $expected) {
            $thumb = new Imagick($this->testStorage."/0.$kind.webp");
            self::assertSame('WEBP', $thumb->getImageFormat());
            self::assertSame($expected, [$thumb->getImageWidth(), $thumb->getImageHeight()]);
            self::assertEmpty($thumb->getImageProfiles());
            self::assertEmpty($thumb->getImageProperties('comment'));
            if ($format === 'PNG') {
                self::assertTrue($thumb->getImageAlphaChannel());
            }
            $thumb->clear();
        }
    }

    public static function pictures(): array
    {
        return [
            'wide JPEG' => ['JPEG', 1600, 800, [448, 224], [120, 60]],
            'transparent portrait PNG' => ['PNG', 400, 800, [140, 280], [60, 120]],
            'square WebP' => ['WEBP', 500, 500, [280, 280], [120, 120]],
            'small photo stays native' => ['PNG', 12, 8, [12, 8], [12, 8]],
            'very thin panorama' => ['PNG', 4096, 1, [448, 1], [120, 1]],
        ];
    }
}
