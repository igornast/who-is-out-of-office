<?php

declare(strict_types=1);

use App\Infrastructure\Security\OAuthAuthorizeTargetPathValidator;
use Symfony\Component\HttpFoundation\Request;

beforeEach(function (): void {
    $this->request = Request::create('/login', 'GET', server: ['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on']);
    $this->validator = new OAuthAuthorizeTargetPathValidator();
});

it('accepts same-origin authorize targets with equivalent default ports', function (string $target): void {
    expect($this->validator->isSafe($this->request, $target))->toBeTrue();
})->with([
    'https://whoisooo.test/oauth/authorize?x=1',
    'https://whoisooo.test:443/oauth/authorize?x=1',
    '/oauth/authorize?x=1',
]);

it('rejects targets that are not exact same-origin authorize paths', function (string $target): void {
    expect($this->validator->isSafe($this->request, $target))->toBeFalse();
})->with([
    'https://user@whoisooo.test/oauth/authorize?x=1',
    'https://:pass@whoisooo.test/oauth/authorize?x=1',
    'http://whoisooo.test/oauth/authorize?x=1',
    'https://whoisooo.test:444/oauth/authorize?x=1',
    '//evil.example/oauth/authorize',
    '/oauth/authorize/../app/x',
    '/oauth/authorizex',
    '/oauth/authorize/',
]);

it('rejects malformed target URLs', function (): void {
    expect($this->validator->isSafe($this->request, 'http://'))->toBeFalse();
});
