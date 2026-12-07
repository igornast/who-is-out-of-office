<?php

declare(strict_types=1);

namespace App\Module\User\UseCase\Command;

use App\Module\User\Exception\ProfileImageNotProcessableException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class StoreProfileImageCommandHandler
{
    public const int MAX_EDGE_PX = 512;
    public const int JPEG_QUALITY = 85;
    public const int WEBP_QUALITY = 85;

    public function __construct(
        #[Autowire('%kernel.project_dir%/public/%profile_images_base_path%')]
        private readonly string $uploadDirectory,
    ) {
    }

    public function handle(string $sourcePath, string $fileName): void
    {
        $size = @getimagesize($sourcePath);
        if (false === $size) {
            throw new ProfileImageNotProcessableException();
        }
        $type = $size[2];
        if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new ProfileImageNotProcessableException();
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            IMAGETYPE_WEBP => @imagecreatefromwebp($sourcePath),
        };
        if (!$image instanceof \GdImage) {
            throw new ProfileImageNotProcessableException();
        }

        $image = $this->resize($image, $size[0], $size[1], $type);
        if (IMAGETYPE_JPEG === $type) {
            $image = $this->applyOrientation($image, $sourcePath);
        }
        if (IMAGETYPE_PNG === $type) {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }

        $targetPath = sprintf('%s/%s', $this->uploadDirectory, basename($fileName));
        $written = match ($type) {
            IMAGETYPE_JPEG => imagejpeg($image, $targetPath, self::JPEG_QUALITY),
            IMAGETYPE_PNG => imagepng($image, $targetPath),
            IMAGETYPE_WEBP => imagewebp($image, $targetPath, self::WEBP_QUALITY),
        };
        if (!$written) {
            throw new ProfileImageNotProcessableException();
        }
    }

    private function resize(\GdImage $image, int $width, int $height, int $type): \GdImage
    {
        if ($width <= self::MAX_EDGE_PX && $height <= self::MAX_EDGE_PX) {
            return $image;
        }

        $scale = min(self::MAX_EDGE_PX / $width, self::MAX_EDGE_PX / $height);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        if (IMAGETYPE_PNG === $type || IMAGETYPE_WEBP === $type) {
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
        }

        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
    }

    private function applyOrientation(\GdImage $image, string $sourcePath): \GdImage
    {
        $exif = @exif_read_data($sourcePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return match ($orientation) {
            2 => $this->flip($image, IMG_FLIP_HORIZONTAL),
            3 => $this->rotate($image, 180),
            4 => $this->flip($image, IMG_FLIP_VERTICAL),
            5 => $this->flip($this->rotate($image, 270), IMG_FLIP_HORIZONTAL),
            6 => $this->rotate($image, 270),
            7 => $this->flip($this->rotate($image, 270), IMG_FLIP_VERTICAL),
            8 => $this->rotate($image, 90),
            default => $image,
        };
    }

    private function rotate(\GdImage $image, int $angle): \GdImage
    {
        $rotated = imagerotate($image, $angle, 0);
        assert($rotated instanceof \GdImage);

        return $rotated;
    }

    private function flip(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }
}
