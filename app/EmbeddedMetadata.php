<?php

namespace App;

/** Read embedded metadata without decoding image pixels or launching a process. */
final class EmbeddedMetadata
{
    private const MAX_FILE = 8 * 1024 * 1024;
    private const MAX_PROFILE = 1024 * 1024;
    private const XMP_HEADER = "http://ns.adobe.com/xap/1.0/\0";

    public function read(string $path): array
    {
        $data = file_get_contents($path, length: self::MAX_FILE + 1);
        if ($data === false || strlen($data) > self::MAX_FILE) {
            throw new \RuntimeException('Could not read the uploaded photo.');
        }

        $exif = $xmp = $iptc = $comments = [];
        $profiles = 0;
        foreach ($this->segments($data) as [$type, $value]) {
            if (++$profiles > 64) {
                break;
            }
            switch ($type) {
                case 'APP1':
                    if (str_starts_with($value, self::XMP_HEADER)) {
                        $xmp += $this->xmp(substr($value, strlen(self::XMP_HEADER)));
                        break;
                    }
                    if (!str_starts_with($value, "Exif\0\0")) {
                        break;
                    }
                    // JPEG, PNG and WebP carry the same TIFF directory structure.
                    // Some writers add the six-byte JPEG prefix in WebP as well.
                case 'eXIf':
                case 'EXIF':
                    if (!$exif) {
                        $exif = $this->exif($value);
                    }
                    break;
                case 'XMP ':
                    $xmp += $this->xmp($value);
                    break;
                case 'APP13':
                    $iptc += @iptcparse($value) ?: [];
                    break;
                case 'COM':
                    $comments[] = $value;
                    break;
                default:
                    [$key, $text] = $this->pngText($type, $value);
                    if ($key === 'XML:com.adobe.xmp') {
                        $xmp += $this->xmp($text);
                    } elseif ($text !== '') {
                        $comments[] = $text;
                    }
            }
        }

        $values = [
            $this->userComment($exif), $exif['IFD0']['ImageDescription'] ?? null,
            ...$comments, $xmp['description'] ?? null, $iptc['2#120'][0] ?? null,
            $iptc['2#105'][0] ?? null, $xmp['headline'] ?? null, $xmp['title'] ?? null,
        ];
        $captions = [];
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $text = trim(str_replace("\0", '', $value));
            if (!mb_check_encoding($text, 'UTF-8')) {
                $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
            }
            if ($text !== '') {
                $captions[] = mb_substr($text, 0, 4096);
            }
        }
        return [$exif, $xmp, $captions ? mb_substr(implode("\n", array_unique($captions)), 0, 4096) : null];
    }

    private function segments(string $data): iterable
    {
        $end = strlen($data);
        if (str_starts_with($data, "\xff\xd8")) {
            for ($pos = 2; $pos < $end && $data[$pos] === "\xff";) {
                $pos += strspn($data, "\xff", $pos);
                if ($pos >= $end) break;
                $marker = ord($data[$pos++]);
                if ($marker === 0xda || $marker === 0xd9 || $pos + 2 > $end) break;
                $length = unpack('n', $data, $pos)[1];
                if ($length < 2 || $length > $end - $pos) break;
                $type = match ($marker) { 0xe1 => 'APP1', 0xed => 'APP13', 0xfe => 'COM', default => null };
                if ($type !== null) {
                    yield [$type, substr($data, $pos + 2, $length - 2)];
                }
                $pos += $length;
            }
            return;
        }

        $png = str_starts_with($data, "\x89PNG\r\n\x1a\n");
        if (!$png) {
            if (!str_starts_with($data, 'RIFF') || substr($data, 8, 4) !== 'WEBP') return;
            $end = min($end, 8 + unpack('V', $data, 4)[1]);
        }
        $types = $png ? ['eXIf', 'tEXt', 'zTXt', 'iTXt'] : ['EXIF', 'XMP '];
        for ($pos = $png ? 8 : 12; $pos + 8 <= $end;) {
            $type = substr($data, $pos + ($png ? 4 : 0), 4);
            $length = $png ? unpack('N', $data, $pos)[1] : unpack('V', $data, $pos + 4)[1];
            $payload = $pos + 8;
            $pos = $payload + $length + ($png ? 4 : $length % 2);
            if ($pos > $end || $type === 'IEND') break;
            if ($length <= self::MAX_PROFILE && in_array($type, $types, true)) {
                yield [$type, substr($data, $payload, $length)];
            }
        }
    }

    private function exif(string $value): array
    {
        $tiff = str_starts_with($value, "Exif\0\0") ? substr($value, 6) : $value;
        if (!str_starts_with($tiff, "II\x2a\0") && !str_starts_with($tiff, "MM\0\x2a")) return [];
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $tiff);
            rewind($stream);
            return @exif_read_data($stream, null, true, false) ?: [];
        } finally {
            fclose($stream);
        }
    }

    private function userComment(array $exif): ?string
    {
        $raw = $exif['EXIF']['UserComment'] ?? null;
        if (is_string($raw) && str_starts_with($raw, "UNICODE\0")) {
            $text = substr($raw, 8);
            $encoding = ($exif['COMPUTED']['ByteOrderMotorola'] ?? 1) ? 'UTF-16BE' : 'UTF-16LE';
            if (str_starts_with($text, "\xfe\xff") || str_starts_with($text, "\xff\xfe")) {
                $encoding = $text[0] === "\xfe" ? 'UTF-16BE' : 'UTF-16LE';
                $text = substr($text, 2);
            }
            return mb_convert_encoding($text, 'UTF-8', $encoding);
        }
        return $exif['COMPUTED']['UserComment'] ?? null;
    }

    private function pngText(string $type, string $value): array
    {
        $split = strpos($value, "\0");
        if ($split === false || $split > 79) return ['', ''];
        $key = substr($value, 0, $split);
        if (!in_array(strtolower($key), ['comment', 'description', 'title', 'xml:com.adobe.xmp'], true)) return ['', ''];
        $text = substr($value, $split + 1);
        if ($type === 'iTXt') {
            if (strlen($text) < 4 || ord($text[0]) > 1 || $text[1] !== "\0") return ['', ''];
            $compressed = $text[0] === "\1";
            $fields = explode("\0", substr($text, 2), 3);
            if (count($fields) !== 3) return ['', ''];
            $text = $fields[2];
        } elseif ($type === 'zTXt') {
            if (!str_starts_with($text, "\0")) return ['', ''];
            $compressed = true;
            $text = substr($text, 1);
        } else {
            $compressed = false;
        }
        if ($compressed) {
            $inflated = @gzuncompress($text, self::MAX_PROFILE);
            $text = $inflated === false ? '' : $inflated;
        }
        if ($type !== 'iTXt' && $key !== 'XML:com.adobe.xmp') {
            $text = mb_convert_encoding(substr($text, 0, 8192), 'UTF-8', 'ISO-8859-1');
        }
        return [$key, $key === 'XML:com.adobe.xmp' ? $text : mb_strcut($text, 0, 16384, 'UTF-8')];
    }

    private function xmp(string $packet): array
    {
        // Ignore packets with a DTD. Never enable entity substitution or network access.
        if ($packet === '' || stripos($packet, '<!DOCTYPE') !== false) return [];
        $doc = new \DOMDocument();
        if (!@$doc->loadXML($packet, LIBXML_NONET) || $doc->doctype !== null) return [];
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xpath->registerNamespace('ps', 'http://ns.adobe.com/photoshop/1.0/');
        $xpath->registerNamespace('ex', 'http://ns.adobe.com/exif/1.0/');
        $xpath->registerNamespace('rdf', 'http://www.w3.org/1999/02/22-rdf-syntax-ns#');
        $tags = [];
        foreach (['description' => 'dc:description', 'title' => 'dc:title', 'headline' => 'ps:Headline',
            'lat' => 'ex:GPSLatitude', 'lng' => 'ex:GPSLongitude', 'gpsTime' => 'ex:GPSTimeStamp'] as $key => $name) {
            $node = $xpath->query("//$name/rdf:Alt/rdf:li[@xml:lang='x-default']")->item(0)
                ?? $xpath->query("//$name/rdf:Alt/rdf:li | //@$name")->item(0)
                ?? $xpath->query("//$name")->item(0);
            if ($node !== null) $tags[$key] = trim($node->textContent);
        }
        return $tags;
    }
}
