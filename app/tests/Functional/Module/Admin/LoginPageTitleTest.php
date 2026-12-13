<?php

declare(strict_types=1);

it('renders the translated login page title and username placeholder', function (): void {
    $client = static::createClient();
    $crawler = $client->request('GET', '/login');

    expect($client->getResponse()->getStatusCode())->toBe(200)
        ->and($crawler->filter('title')->text())->toBe("Who's OOO | Sign In")
        ->and($crawler->filter('input[name="_username"]')->attr('placeholder'))->toBe('you@company.com');
});
