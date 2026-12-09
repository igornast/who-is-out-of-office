<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

it('does not send OAuth PII or request bodies to Sentry', function (): void {
    $options = Yaml::parseFile(__DIR__.'/../../../config/packages/sentry.yaml')['when@prod']['sentry']['options'];

    expect($options['send_default_pii'])->toBeFalse()
        ->and($options['max_request_body_size'])->toBe('none');
});
