<?php

declare(strict_types=1);

use App\Tests\_fixtures\EnvOverride;

it('resolves slack.enabled from SLACK_ENABLED', function (?string $value, bool $expected): void {
    EnvOverride::run('SLACK_ENABLED', $value, function () use ($expected): void {
        static::ensureKernelShutdown();
        static::bootKernel();

        expect(static::getContainer()->getParameter('slack.enabled'))->toBe($expected);
    });
})->with([
    'unset' => [null, true],
    'empty' => ['', true],
    'whitespace' => ['   ', true],
    'true' => ['true', true],
    'false' => ['false', false],
    'zero' => ['0', false],
    'typo' => ['ture', false],
]);

it('exposes slack_enabled as a Twig global', function (?string $value, bool $expected): void {
    EnvOverride::run('SLACK_ENABLED', $value, function () use ($expected): void {
        static::ensureKernelShutdown();
        static::bootKernel();

        expect(static::getContainer()->get('twig')->getGlobals()['slack_enabled'])->toBe($expected);
    });
})->with([
    'unset' => [null, true],
    'empty' => ['', true],
    'whitespace' => ['   ', true],
    'true' => ['true', true],
    'false' => ['false', false],
    'zero' => ['0', false],
    'typo' => ['ture', false],
]);
