<?php

declare(strict_types=1);

namespace App\Tests\_fixtures;

class EnvOverride
{
    public static function run(string $name, ?string $value, callable $callback): mixed
    {
        $serverExists = array_key_exists($name, $_SERVER);
        $serverValue = $_SERVER[$name] ?? null;
        $envExists = array_key_exists($name, $_ENV);
        $envValue = $_ENV[$name] ?? null;
        $processValue = getenv($name);

        if (null === $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        } else {
            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv(sprintf('%s=%s', $name, $value));
        }

        try {
            return $callback();
        } finally {
            if ($serverExists) {
                $_SERVER[$name] = $serverValue;
            } else {
                unset($_SERVER[$name]);
            }

            if ($envExists) {
                $_ENV[$name] = $envValue;
            } else {
                unset($_ENV[$name]);
            }

            if (false === $processValue) {
                putenv($name);
            } else {
                putenv(sprintf('%s=%s', $name, $processValue));
            }
        }
    }
}
