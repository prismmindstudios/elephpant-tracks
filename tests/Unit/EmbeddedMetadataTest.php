<?php

namespace Tests\Unit;

use App\PhotoMetadata;
use Tests\TestCase;

final class EmbeddedMetadataTest extends TestCase
{
    public function test_native_png_text_handles_latin1_compressed_text_and_international_comments(): void
    {
        $photo = $this->withChunks([
            ['tEXt', "Description\0Caf\xe9"],
            ['zTXt', "Comment\0\0".gzcompress('0')],
            ['iTXt', "Comment\0\1\0en\0Comment\0".gzcompress('東京')],
            ['iTXt', "Title\0\0\0\0\0After dark"],
        ]);
        self::assertSame("Café\n0\n東京\nAfter dark", $photo['comment']);
    }

    public function test_xmp_alternate_language_attributes_gps_and_utc_survive_without_exif(): void
    {
        $xml = '<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"
            xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:ex="http://ns.adobe.com/exif/1.0/">
            <rdf:Description ex:GPSLatitude="33,52.5S" ex:GPSLongitude="151,12,54E" ex:GPSTimeStamp="2026-10-08T23:59:45Z" dc:title="Sky">
                <dc:description><rdf:Alt><rdf:li xml:lang="fr">Nuit</rdf:li><rdf:li xml:lang="x-default">Night</rdf:li></rdf:Alt></dc:description>
            </rdf:Description></rdf:RDF>';
        $photo = $this->withChunks([['iTXt', "XML:com.adobe.xmp\0\0\0\0\0".$xml]]);
        self::assertSame("Night\nSky", $photo['comment']);
        self::assertEqualsWithDelta(-33.875, $photo['lat'], 1e-9);
        self::assertEqualsWithDelta(151.215, $photo['lng'], 1e-9);
        self::assertSame('2026-10-08T23:59:45.000000Z', $photo['capturedAt']);
    }

    public function test_unreadable_optional_metadata_keeps_the_remaining_caption(): void
    {
        $photo = $this->withChunks([
            ['eXIf', 'not an EXIF directory'], ['zTXt', "Comment\0\0damaged"],
            ['iTXt', "XML:com.adobe.xmp\0\0\0\0\0<!DOCTYPE packet><packet/>"],
            ['tEXt', "Comment\0Readable caption"],
        ]);
        self::assertNull($photo['lat']);
        self::assertNull($photo['capturedAt']);
        self::assertSame('Readable caption', $photo['comment']);
    }

    private function withChunks(array $chunks): array
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGNsYGhgYGBgYmBgYGBgAAAMKgEEhS+DLgAAAABJRU5ErkJggg==', true);
        $metadata = '';
        foreach ($chunks as [$type, $value]) {
            $metadata .= pack('N', strlen($value)).$type.$value.pack('N', crc32($type.$value));
        }
        $path = $this->testStorage.'/text.png';
        file_put_contents($path, substr($png, 0, -12).$metadata.substr($png, -12));
        return app(PhotoMetadata::class)->read($path);
    }
}
