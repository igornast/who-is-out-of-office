<?php

declare(strict_types=1);

use App\Infrastructure\OAuth\ClientMetadataDocumentFetcher;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

it('does not send a metadata request through the configured proxy', function (): void {
    if (!extension_loaded('curl')) {
        $this->markTestSkipped('The curl extension is required for the direct-connection contract.');
    }

    withEnvOverride('https_proxy', 'http://127.0.0.2:9', function (): void {
        $client = new NoPrivateNetworkHttpClient(new CurlHttpClient(), null, ['127.0.0.1/32']);

        try {
            $client->request('GET', 'https://cimd.test:9/m', ClientMetadataDocumentFetcher::TRANSPORT_OPTIONS + [
                'resolve' => ['cimd.test' => '127.0.0.1'],
                'timeout' => 1.0,
            ])->getContent();
        } catch (TransportExceptionInterface $exception) {
            expect($exception->getMessage())->toContain('cimd.test')->not->toContain('127.0.0.2');

            return;
        }

        throw new RuntimeException('Expected a direct transport failure.');
    });
});

it('would expose the proxy address when no_proxy is omitted', function (): void {
    if (!extension_loaded('curl')) {
        $this->markTestSkipped('The curl extension is required for the direct-connection contract.');
    }

    withEnvOverride('https_proxy', 'http://127.0.0.2:9', function (): void {
        $client = new NoPrivateNetworkHttpClient(new CurlHttpClient(), null, ['127.0.0.1/32']);

        try {
            $client->request('GET', 'https://cimd.test:9/m', array_diff_key(ClientMetadataDocumentFetcher::TRANSPORT_OPTIONS, ['no_proxy' => true]) + [
                'resolve' => ['cimd.test' => '127.0.0.1'],
                'timeout' => 1.0,
            ])->getContent();
        } catch (TransportExceptionInterface $exception) {
            expect($exception->getMessage())->toContain('127.0.0.2');

            return;
        }

        throw new RuntimeException('Expected a proxy transport failure.');
    });
});
