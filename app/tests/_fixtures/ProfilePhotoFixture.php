<?php

declare(strict_types=1);

namespace App\Tests\_fixtures;

class ProfilePhotoFixture
{
    private static array $paths = [];

    public static function jpegOfSize(int $bytes): string
    {
        $fixture = __DIR__.'/files/profile-photo.jpg';
        $path = self::createPath();

        $fixtureSize = filesize($fixture);
        if (false === $fixtureSize) {
            throw new \RuntimeException('Unable to read the profile photo fixture.');
        }

        if (!copy($fixture, $path)) {
            throw new \RuntimeException('Unable to copy the profile photo fixture.');
        }

        if (false === file_put_contents($path, str_repeat("\0", $bytes - $fixtureSize), FILE_APPEND)) {
            throw new \RuntimeException('Unable to enlarge the temporary profile photo.');
        }

        return $path;
    }

    public static function fromContents(string $contents, int $bytes): string
    {
        $path = self::createPath();

        if (false === file_put_contents($path, str_pad($contents, $bytes, "\0"))) {
            throw new \RuntimeException('Unable to create photo fixture.');
        }

        return $path;
    }

    public static function jpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $color);

        return self::writeImage($image, 'jpeg');
    }

    public static function png(int $width, int $height, bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $color = $transparent
            ? imagecolorallocatealpha($image, 0, 0, 0, 127)
            : imagecolorallocatealpha($image, 255, 255, 255, 0);
        imagefill($image, 0, 0, $color);

        return self::writeImage($image, 'png');
    }

    public static function webp(int $width, int $height, bool $transparent = false): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $color = $transparent
            ? imagecolorallocatealpha($image, 0, 0, 0, 127)
            : imagecolorallocatealpha($image, 255, 255, 255, 0);
        imagefill($image, 0, 0, $color);

        return self::writeImage($image, 'webp');
    }

    public static function gif(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $color);

        return self::writeImage($image, 'gif');
    }

    public static function quadrantJpeg(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        $colors = [
            imagecolorallocate($image, 255, 0, 0),
            imagecolorallocate($image, 0, 255, 0),
            imagecolorallocate($image, 0, 0, 255),
            imagecolorallocate($image, 255, 255, 0),
        ];
        $halfWidth = intdiv($width, 2);
        $halfHeight = intdiv($height, 2);
        imagefilledrectangle($image, 0, 0, $halfWidth - 1, $halfHeight - 1, $colors[0]);
        imagefilledrectangle($image, $halfWidth, 0, $width - 1, $halfHeight - 1, $colors[1]);
        imagefilledrectangle($image, 0, $halfHeight, $halfWidth - 1, $height - 1, $colors[2]);
        imagefilledrectangle($image, $halfWidth, $halfHeight, $width - 1, $height - 1, $colors[3]);

        return self::writeImage($image, 'jpeg');
    }

    public static function withExif(string $jpegPath, int $orientation, bool $withGps = true): string
    {
        $jpeg = file_get_contents($jpegPath);
        if (false === $jpeg || !str_starts_with($jpeg, "\xFF\xD8")) {
            throw new \RuntimeException('Unable to read JPEG fixture.');
        }

        $ifdEntries = 1 + ($withGps ? 1 : 0);
        $ifd = pack('v', $ifdEntries);
        $ifd .= pack('v2V', 0x0112, 3, 1).pack('v', $orientation).pack('v', 0);

        if ($withGps) {
            $gpsOffset = 8 + 2 + (12 * $ifdEntries) + 4;
            $gpsIfdOffset = $gpsOffset + 2 + (12 * 2) + 4;
            $latitudeOffset = $gpsIfdOffset;
            $ifd .= pack('v2V2', 0x8825, 4, 1, $gpsOffset);
            $ifd .= pack('V', 0);
            $ifd .= pack('v', 2);
            $ifd .= pack('v2V', 1, 2, 2)."N\0\0\0";
            $ifd .= pack('v2V2', 2, 5, 3, $latitudeOffset);
            $ifd .= pack('V', 0);
            $ifd .= pack('V2V2V2', 1, 1, 2, 1, 3, 1);
        } else {
            $ifd .= pack('V', 0);
        }

        $payload = "Exif\0\0II*\0".pack('V', 8).$ifd;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $path = self::createPath();
        if (false === file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2))) {
            throw new \RuntimeException('Unable to create EXIF profile photo.');
        }

        return $path;
    }

    public static function pngHeaderOnly(int $width, int $height): string
    {
        $contents = "\x89PNG\r\n\x1a\n"
            .self::pngChunk('IHDR', pack('N2', $width, $height)."\x08\x02\x00\x00\x00");

        $path = self::createPath();
        if (false === file_put_contents($path, $contents)) {
            throw new \RuntimeException('Unable to create PNG header fixture.');
        }

        return $path;
    }

    public static function undecodablePng(int $width = 64, int $height = 64): string
    {
        $contents = "\x89PNG\r\n\x1a\n"
            .self::pngChunk('IHDR', pack('N2', $width, $height)."\x08\x02\x00\x00\x00")
            .self::pngChunk('IDAT', str_repeat("\xAB", 64))
            .self::pngChunk('IEND', '');

        $path = self::createPath();
        if (false === file_put_contents($path, $contents)) {
            throw new \RuntimeException('Unable to create undecodable PNG fixture.');
        }

        return $path;
    }

    public static function cleanup(): void
    {
        foreach (self::$paths as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Unable to remove temporary profile photo.');
            }
        }

        self::$paths = [];
    }

    private static function createPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'profile-photo-');

        if (false === $path) {
            throw new \RuntimeException('Unable to create a temporary profile photo.');
        }

        self::$paths[] = $path;

        return $path;
    }

    private static function writeImage(\GdImage $image, string $format): string
    {
        $path = self::createPath();
        $written = match ($format) {
            'jpeg' => imagejpeg($image, $path, 100),
            'png' => imagepng($image, $path),
            'webp' => imagewebp($image, $path, 100),
            'gif' => imagegif($image, $path),
        };
        if (!$written) {
            throw new \RuntimeException('Unable to create profile photo.');
        }

        return $path;
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
