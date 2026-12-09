<?php

declare(strict_types=1);

use App\Infrastructure\Security\OAuthAwareTwoFactorSuccessHandler;
use App\Infrastructure\Security\OAuthAuthorizeTargetPathValidator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

beforeEach(function (): void {
    $this->successRequest = static function (?string $target = null, array $server = []): Request {
        $request = Request::create('/oauth/authorize', 'GET', server: array_replace(['HTTP_HOST' => 'whoisooo.test', 'HTTPS' => 'on'], $server));
        $request->setSession(new Session(new MockArraySessionStorage()));
        if (null !== $target) {
            $request->getSession()->set('_security.main.target_path', $target);
        }

        return $request;
    };
});

it('returns to a saved same-origin authorize path and clears it', function (): void {
    $request = ($this->successRequest)('/oauth/authorize?client_id=client');
    $response = (new OAuthAwareTwoFactorSuccessHandler(new OAuthAuthorizeTargetPathValidator()))->onAuthenticationSuccess($request, new UsernamePasswordToken(new InMemoryUser('user', 'password'), 'main'));

    expect($response->getTargetUrl())->toBe('/oauth/authorize?client_id=client')
        ->and($request->getSession()->get('_security.main.target_path'))->toBeNull();
});

it('rejects every open redirect target and falls back to the dashboard', function (string $target): void {
    $request = ($this->successRequest)($target);
    $response = (new OAuthAwareTwoFactorSuccessHandler(new OAuthAuthorizeTargetPathValidator()))->onAuthenticationSuccess($request, new UsernamePasswordToken(new InMemoryUser('user', 'password'), 'main'));

    expect($response->getTargetUrl())->toBe('/app/dashboard')
        ->and($request->getSession()->get('_security.main.target_path'))->toBeNull();
})->with([
    'https://evil.example/oauth/authorize',
    'http://whoisooo.test/oauth/authorize',
    'https://whoisooo.test:444/oauth/authorize',
    'https://whoisooo.test@evil.example/oauth/authorize',
    '//evil.example/oauth/authorize',
    '/oauth/authorize/../app/x',
    '/oauth/authorizex',
    '/oauth/authorize/',
    '/app/other',
]);

it('goes to the dashboard when no target is saved', function (): void {
    expect((new OAuthAwareTwoFactorSuccessHandler(new OAuthAuthorizeTargetPathValidator()))->onAuthenticationSuccess(($this->successRequest)(), new UsernamePasswordToken(new InMemoryUser('user', 'password'), 'main'))->getTargetUrl())->toBe('/app/dashboard');
});

it('rejects a target when either userinfo component is present', function (string $target): void {
    $request = ($this->successRequest)($target);
    $response = (new OAuthAwareTwoFactorSuccessHandler(new OAuthAuthorizeTargetPathValidator()))->onAuthenticationSuccess($request, new UsernamePasswordToken(new InMemoryUser('user', 'password'), 'main'));

    expect($response->getTargetUrl())->toBe('/app/dashboard');
})->with([
    'https://user@whoisooo.test/oauth/authorize?x=1',
    'https://:pass@whoisooo.test/oauth/authorize?x=1',
]);

it('follows absolute same-origin authorize targets with equivalent default ports', function (string $target): void {
    $request = ($this->successRequest)($target);
    $response = (new OAuthAwareTwoFactorSuccessHandler(new OAuthAuthorizeTargetPathValidator()))->onAuthenticationSuccess($request, new UsernamePasswordToken(new InMemoryUser('user', 'password'), 'main'));

    expect($response->getTargetUrl())->toBe($target);
})->with([
    'https://whoisooo.test/oauth/authorize?x=1',
    'https://whoisooo.test:443/oauth/authorize?x=1',
]);
