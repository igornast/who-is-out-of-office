<?php

declare(strict_types=1);

namespace App\Tests\_fixtures;

use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerInterface;

class StoredProfilePhotoFixture
{
    /** @var list<string> */
    private static array $paths = [];

    public static function uploadDirectory(ContainerInterface $container): string
    {
        return sprintf(
            '%s/public/%s',
            $container->getParameter('kernel.project_dir'),
            $container->getParameter('profile_images_base_path'),
        );
    }

    public static function store(string $uploadDirectory): string
    {
        $fileName = sprintf('test-photo-%s.jpg', Uuid::uuid4()->toString());
        $path = sprintf('%s/%s', $uploadDirectory, $fileName);

        if (!copy(__DIR__.'/files/profile-photo.jpg', $path)) {
            throw new \RuntimeException('Unable to copy the stored profile photo fixture.');
        }

        self::$paths[] = $path;

        return $fileName;
    }

    public static function track(string $path): void
    {
        self::$paths[] = $path;
    }

    public static function cleanup(): void
    {
        foreach (self::$paths as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException('Unable to remove the stored profile photo fixture.');
            }
        }

        self::$paths = [];
    }
}
