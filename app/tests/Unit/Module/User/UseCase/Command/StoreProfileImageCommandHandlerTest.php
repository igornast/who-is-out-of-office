<?php

declare(strict_types=1);

use App\Module\User\Exception\ProfileImageNotProcessableException;
use App\Module\User\UseCase\Command\StoreProfileImageCommandHandler;
use App\Tests\_fixtures\ProfilePhotoFixture;

beforeEach(function (): void {
    $this->uploadDirectory = sys_get_temp_dir().'/profile_images_test_'.uniqid();
    mkdir($this->uploadDirectory, 0777, true);
    $this->handler = new StoreProfileImageCommandHandler(uploadDirectory: $this->uploadDirectory);
});

afterEach(function (): void {
    foreach (glob($this->uploadDirectory.'/*') as $file) {
        unlink($file);
    }
    if (is_dir($this->uploadDirectory)) {
        rmdir($this->uploadDirectory);
    }
    ProfilePhotoFixture::cleanup();
});

it('scales a large JPEG so its longest edge is 512 px', function (): void {
    $this->handler->handle(ProfilePhotoFixture::jpeg(1600, 1200), 'avatar.jpg');

    $size = getimagesize($this->uploadDirectory.'/avatar.jpg');

    expect($size[0])->toBe(512)
        ->and($size[1])->toBe(384)
        ->and($size[2])->toBe(IMAGETYPE_JPEG);
});

it('scales a portrait PNG by its height', function (): void {
    $this->handler->handle(ProfilePhotoFixture::png(600, 1200), 'avatar.png');

    $size = getimagesize($this->uploadDirectory.'/avatar.png');

    expect($size[0])->toBe(256)
        ->and($size[1])->toBe(512)
        ->and($size[2])->toBe(IMAGETYPE_PNG);
});

it('scales a WebP photo and keeps it WebP', function (): void {
    $this->handler->handle(ProfilePhotoFixture::webp(1024, 768), 'avatar.webp');

    $size = getimagesize($this->uploadDirectory.'/avatar.webp');

    expect($size[0])->toBe(512)
        ->and($size[1])->toBe(384)
        ->and($size[2])->toBe(IMAGETYPE_WEBP);
});

it('does not upscale a small photo', function (): void {
    $this->handler->handle(ProfilePhotoFixture::jpeg(300, 200), 'avatar.jpg');

    $size = getimagesize($this->uploadDirectory.'/avatar.jpg');

    expect($size[0])->toBe(300)->and($size[1])->toBe(200);
});

it('keeps PNG transparency', function (): void {
    $this->handler->handle(ProfilePhotoFixture::png(800, 800, transparent: true), 'avatar.png');
    $image = imagecreatefrompng($this->uploadDirectory.'/avatar.png');
    $color = imagecolorsforindex($image, imagecolorat($image, 0, 0));

    expect($color['alpha'])->toBe(127);
});

it('keeps PNG transparency when no resize is needed', function (): void {
    $this->handler->handle(ProfilePhotoFixture::png(200, 200, transparent: true), 'avatar.png');
    $image = imagecreatefrompng($this->uploadDirectory.'/avatar.png');
    $color = imagecolorsforindex($image, imagecolorat($image, 0, 0));

    expect($color['alpha'])->toBe(127);
});

it('keeps WebP transparency', function (int $width, int $height): void {
    $this->handler->handle(ProfilePhotoFixture::webp($width, $height, transparent: true), 'avatar.webp');
    $image = imagecreatefromwebp($this->uploadDirectory.'/avatar.webp');
    $color = imagecolorsforindex($image, imagecolorat($image, 0, 0));

    expect($color['alpha'])->toBe(127);
})->with([
    [200, 200],
    [800, 800],
]);

it('drops the EXIF block including GPS', function (): void {
    $this->handler->handle(ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(1600, 1200), 1), 'avatar.jpg');
    $stored = $this->uploadDirectory.'/avatar.jpg';
    $data = @exif_read_data($stored);

    expect(file_get_contents($stored))->not->toContain("Exif\0\0")
        ->and($data)->not->toHaveKey('Orientation')
        ->and($data)->not->toHaveKey('GPSLatitudeRef')
        ->and($data)->not->toHaveKey('GPSLatitude');
});

it('drops EXIF from a photo that needs no resizing', function (): void {
    $this->handler->handle(ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(300, 200), 1), 'avatar.jpg');
    $stored = $this->uploadDirectory.'/avatar.jpg';

    expect(file_get_contents($stored))->not->toContain("Exif\0\0")
        ->and(@exif_read_data($stored))->not->toHaveKey('Orientation');
});

it('applies the EXIF orientation before dropping it', function (int $orientation, int $width, int $height, string $topLeft, string $topRight): void {
    $this->handler->handle(
        ProfilePhotoFixture::withExif(ProfilePhotoFixture::quadrantJpeg(400, 200), $orientation),
        'avatar.jpg',
    );
    $stored = $this->uploadDirectory.'/avatar.jpg';
    $image = imagecreatefromjpeg($stored);
    $size = getimagesize($stored);
    $leftColor = imagecolorsforindex($image, imagecolorat($image, intdiv($width, 4), intdiv($height, 4)));
    $rightColor = imagecolorsforindex($image, imagecolorat($image, intdiv($width * 3, 4), intdiv($height, 4)));
    $dominant = static function (array $color): string {
        if ($color['red'] > 180 && $color['green'] > 180 && $color['blue'] < 150) {
            return 'yellow';
        }
        if ($color['red'] > $color['green'] && $color['red'] > $color['blue']) {
            return 'red';
        }
        if ($color['green'] > $color['red'] && $color['green'] > $color['blue']) {
            return 'green';
        }

        return 'blue';
    };

    expect($size[0])->toBe($width)
        ->and($size[1])->toBe($height)
        ->and($dominant($leftColor))->toBe($topLeft)
        ->and($dominant($rightColor))->toBe($topRight);
})->with([
    [1, 400, 200, 'red', 'green'],
    [2, 400, 200, 'green', 'red'],
    [3, 400, 200, 'yellow', 'blue'],
    [4, 400, 200, 'blue', 'yellow'],
    [5, 200, 400, 'red', 'blue'],
    [6, 200, 400, 'blue', 'red'],
    [7, 200, 400, 'yellow', 'green'],
    [8, 200, 400, 'green', 'yellow'],
]);

it('applies the orientation after downscaling a large portrait phone photo', function (): void {
    $this->handler->handle(
        ProfilePhotoFixture::withExif(ProfilePhotoFixture::quadrantJpeg(1600, 1200), 6),
        'avatar.jpg',
    );

    $size = getimagesize($this->uploadDirectory.'/avatar.jpg');

    expect($size[0])->toBe(384)->and($size[1])->toBe(512);
});

it('writes only inside the upload directory', function (): void {
    $outsidePath = dirname($this->uploadDirectory).'/evil.jpg';
    if (is_file($outsidePath)) {
        unlink($outsidePath);
    }

    try {
        $this->handler->handle(ProfilePhotoFixture::jpeg(10, 10), '../evil.jpg');

        expect(file_exists($outsidePath))->toBeFalse()
            ->and(file_exists($this->uploadDirectory.'/evil.jpg'))->toBeTrue();
    } finally {
        if (is_file($outsidePath)) {
            unlink($outsidePath);
        }
    }
});

it('throws when the file is not a supported image', function (): void {
    $source = ProfilePhotoFixture::fromContents('not an image', 12);

    expect(fn () => $this->handler->handle($source, 'avatar.jpg'))
        ->toThrow(ProfileImageNotProcessableException::class);
});

it('throws and writes no file when a PNG cannot be decoded', function (): void {
    expect(fn () => $this->handler->handle(ProfilePhotoFixture::undecodablePng(), 'avatar.png'))
        ->toThrow(ProfileImageNotProcessableException::class);

    expect(glob($this->uploadDirectory.'/*'))->toHaveCount(0);
});

it('throws and writes no file for a supported but unprocessable image type', function (): void {
    expect(fn () => $this->handler->handle(ProfilePhotoFixture::gif(10, 10), 'avatar.gif'))
        ->toThrow(ProfileImageNotProcessableException::class);

    expect(glob($this->uploadDirectory.'/*'))->toHaveCount(0);
});

it('throws when the processed image cannot be written', function (): void {
    $handler = new StoreProfileImageCommandHandler(sys_get_temp_dir().'/profile_images_missing_'.uniqid());

    expect(fn () => $handler->handle(ProfilePhotoFixture::jpeg(10, 10), 'avatar.jpg'))
        ->toThrow(ProfileImageNotProcessableException::class);
});
