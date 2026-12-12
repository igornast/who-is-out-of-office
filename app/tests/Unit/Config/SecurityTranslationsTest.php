<?php

declare(strict_types=1);

use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

dataset('throttleMessages', [
    'later' => [null, 'Too many failed sign-in attempts. Please try again later.'],
    'one minute' => [1, 'Too many failed sign-in attempts. Please try again in 1 minute.'],
    'several minutes' => [15, 'Too many failed sign-in attempts. Please try again in 15 minutes.'],
]);

it('translates every login throttling message key', function (?int $minutes, string $expected): void {
    $translator = new Translator('en');
    $translator->addLoader('yaml', new YamlFileLoader());
    $translator->addResource('yaml', __DIR__.'/../../../translations/security.en.yaml', 'en', 'security');
    $exception = new TooManyLoginAttemptsAuthenticationException($minutes);

    expect($translator->trans($exception->getMessageKey(), $exception->getMessageData(), 'security'))->toBe($expected);
})->with('throttleMessages');
