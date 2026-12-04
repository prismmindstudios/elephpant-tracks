<?php

namespace App;

use DomainException;
use Illuminate\Support\Facades\File;
use Imagick;
use ImagickException;

final class PhotoPreviews
{
    public const MAX_SIDE = 12000;
    public const MAX_PIXELS = 48000000;
    // Largest first so the second resize can reuse the already reduced image.
    public const SIZES = ['map' => [448, 280], 'small' => [120, 120]];

    public function inspect(string $source): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $size = @getimagesize($source);
        if (!isset(config('tracks.photo_types')[$mime]) || ($size['mime'] ?? null) !== $mime
            || $size[0] < 1 || $size[1] < 1) {
            throw new DomainException('is not a readable JPEG, PNG, or WebP image.');
        }
        if (max($size[0], $size[1]) > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new DomainException('exceeds the 48 megapixel or 12,000 pixel side limit.');
        }
        return $mime;
    }

    /** The source and destination paths are allocated by the app, never supplied by a client. */
    public function generate(string $source, string $mime, string $directory, int $index): void
    {
        $coder = match ($mime) {
            'image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WEBP',
        };
        foreach ([
            Imagick::RESOURCETYPE_MEMORY => 96 << 20,
            Imagick::RESOURCETYPE_MAP => 192 << 20,
            Imagick::RESOURCETYPE_DISK => 512 << 20,
            Imagick::RESOURCETYPE_THREAD => 2,
            Imagick::RESOURCETYPE_WIDTH => self::MAX_SIDE,
            Imagick::RESOURCETYPE_HEIGHT => self::MAX_SIDE,
            Imagick::RESOURCETYPE_LISTLENGTH => 64,
        ] as $resource => $limit) {
            Imagick::setResourceLimit($resource, min(Imagick::getResourceLimit($resource), $limit));
        }

        $image = new Imagick();
        try {
            $image->setOption('jpeg:size', '896x896');
            $image->readImage($coder.':'.$source.'[0]');
            $image->autoOrient();
            if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
                $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            }
            $image->stripImage();
            $image->setImageFormat('WEBP');
            $image->setImageCompressionQuality(78);
            foreach (self::SIZES as $kind => [$width, $height]) {
                if ($image->getImageWidth() > $width || $image->getImageHeight() > $height) {
                    $image->thumbnailImage($width, $height, true);
                }
                $bytes = $image->getImageBlob();
                if ($bytes === '') {
                    throw new \RuntimeException('ImageMagick returned an empty preview.');
                }
                File::replace("$directory/$index.$kind.webp", $bytes, 0600);
            }
        } catch (ImagickException $error) {
            throw new DomainException('could not be decoded or resized within the image processing limits.', 0, $error);
        } finally {
            $image->clear();
        }
    }
}
