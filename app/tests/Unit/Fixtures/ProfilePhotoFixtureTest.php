<?php

declare(strict_types=1);

use App\Tests\_fixtures\ProfilePhotoFixture;

afterEach(function (): void {
    ProfilePhotoFixture::cleanup();
});

it('writes an EXIF block that exif_read_data reads back', function (int $orientation): void {
    $data = exif_read_data(ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(40, 20), $orientation));

    expect($data['Orientation'])->toBe($orientation)
        ->and($data['GPSLatitudeRef'])->toBe('N')
        ->and($data['GPSLatitude'])->toBe(['1/1', '2/1', '3/1']);
})->with(range(1, 8));

it('keeps the JPEG decodable after adding EXIF', function (): void {
    $path = ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(40, 20), 1);
    $size = getimagesize($path);

    expect($size[0])->toBe(40)
        ->and($size[1])->toBe(20)
        ->and($size[2])->toBe(IMAGETYPE_JPEG)
        ->and(imagecreatefromjpeg($path))->toBeInstanceOf(GdImage::class);
});

it('writes no GPS when asked not to', function (): void {
    $data = exif_read_data(ProfilePhotoFixture::withExif(ProfilePhotoFixture::jpeg(40, 20), 1, withGps: false));

    expect($data)->not->toHaveKey('GPSLatitudeRef');
});

it('builds a PNG whose header reads but which GD cannot decode', function (): void {
    $path = ProfilePhotoFixture::undecodablePng();
    $size = getimagesize($path);

    expect($size[0])->toBe(64)
        ->and($size[1])->toBe(64)
        ->and($size[2])->toBe(IMAGETYPE_PNG)
        ->and(@imagecreatefromstring(file_get_contents($path)))->toBeFalse();
});

it('builds a PNG header that reports the requested size', function (): void {
    $size = getimagesize(ProfilePhotoFixture::pngHeaderOnly(10000, 6000));

    expect($size[0])->toBe(10000)
        ->and($size[1])->toBe(6000)
        ->and($size[2])->toBe(IMAGETYPE_PNG);
});
