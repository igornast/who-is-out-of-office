<?php

declare(strict_types=1);

use App\Module\OAuth\Service\ClientMetadataValidator;
use App\Module\OAuth\Service\RedirectUriValidator;
use App\Module\OAuth\Service\StaticClientRegistry;
use Symfony\Component\Yaml\Yaml;

it('keeps the production static client list empty', function (): void {
    $config = Yaml::parseFile(__DIR__.'/../../../config/packages/oauth.yaml');

    expect($config['parameters']['oauth.static_clients'])->toBe([]);
});

it('configures the test static client', function (): void {
    $config = Yaml::parseFile(__DIR__.'/../../../config/packages/oauth.yaml');
    $clients = $config['when@test']['parameters']['oauth.static_clients'];
    $registry = new StaticClientRegistry($clients, new ClientMetadataValidator(new RedirectUriValidator()));

    expect($registry->find('whoisooo-test-client'))->not->toBeNull();
});
