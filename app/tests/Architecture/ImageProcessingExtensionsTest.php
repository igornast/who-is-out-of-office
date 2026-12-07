<?php

declare(strict_types=1);

it('has the exif extension for photo orientation', function (): void {
    expect(extension_loaded('exif'))->toBeTrue();
});

it('has GD with JPEG, PNG and WebP support for photo resizing', function (): void {
    expect(extension_loaded('gd'))->toBeTrue();
    expect(gd_info())->toMatchArray([
        'JPEG Support' => true,
        'PNG Support' => true,
        'WebP Support' => true,
    ]);
});
