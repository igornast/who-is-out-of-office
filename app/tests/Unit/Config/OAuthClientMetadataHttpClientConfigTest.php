<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

it('configures a guarded metadata client and test fakes', function (): void {
    $config = Yaml::parseFile(__DIR__.'/../../../config/services.yaml');

    expect($config['services']['oauth.client_metadata_http_client']['class'])
        ->toBe('Symfony\\Component\\HttpClient\\NoPrivateNetworkHttpClient')
        ->and($config['services']['oauth.client_metadata_http_client']['arguments'])
        ->toContain('@http_client')
        ->and($config['services']['App\\Infrastructure\\OAuth\\ClientMetadataDocumentFetcher']['arguments']['$httpClient'])
        ->toBe('@oauth.client_metadata_http_client')
        ->and($config['when@test']['services']['App\\Infrastructure\\OAuth\\HostResolverInterface'])
        ->toBe('@App\\Tests\\_fixtures\\OAuth\\FakeHostResolver')
        ->and($config['when@test']['services']['oauth.client_metadata_http_client']['class'])
        ->toBe('Symfony\\Component\\HttpClient\\MockHttpClient')
        ->and($config['when@test']['services']['oauth.client_metadata_http_client']['arguments'])
        ->toContain('@App\\Tests\\_fixtures\\OAuth\\ClientMetadataHttpResponses');
});
