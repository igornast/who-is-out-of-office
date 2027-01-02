<?php

declare(strict_types=1);

use App\Infrastructure\Email\Message\SendPasswordResetEmailMessage;
use App\Module\User\Controller\PasswordResetRequestController;
use App\Shared\Facade\EmailFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

function makePasswordResetLimiter(string $id, int $limit): RateLimiterFactory
{
    return new RateLimiterFactory(
        ['id' => $id, 'policy' => 'fixed_window', 'limit' => $limit, 'interval' => '1 hour'],
        new InMemoryStorage(),
    );
}

beforeEach(function (): void {
    $this->userFacade = mock(UserFacadeInterface::class);
    $this->emailFacade = mock(EmailFacadeInterface::class);
    $this->translator = mock(TranslatorInterface::class);
    $this->translator->allows('trans')->andReturnUsing(fn (string $id) => $id);
    $this->logger = mock(LoggerInterface::class);

    $this->form = mock(FormInterface::class);
    $this->form->allows('createView')->andReturn(mock(FormView::class));

    $this->capturedDto = null;
    $formFactory = mock(FormFactoryInterface::class);
    $formFactory->allows('create')->andReturnUsing(function (string $type, mixed $data) {
        $this->capturedDto = $data;

        return $this->form;
    });

    $urlGenerator = mock(UrlGeneratorInterface::class);
    $urlGenerator->allows('generate')->andReturn('/redirect-url');

    $flashBag = mock(FlashBagInterface::class);
    $flashBag->allows('add');
    $session = mock(Session::class);
    $session->allows('getFlashBag')->andReturn($flashBag);
    $requestStack = new RequestStack();
    $req = Request::create('/password-reset/request');
    $req->setSession($session);
    $requestStack->push($req);

    $twig = mock(Twig\Environment::class);
    $this->renderedContext = [];
    $twig->allows('render')->andReturnUsing(function (string $view, array $context): string {
        $this->renderedContext = $context;

        return '<html></html>';
    });

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('form.factory')->andReturn($formFactory);
    $container->allows('get')->with('router')->andReturn($urlGenerator);
    $container->allows('get')->with('request_stack')->andReturn($requestStack);
    $container->allows('get')->with('twig')->andReturn($twig);

    $this->controller = new PasswordResetRequestController(
        userFacade: $this->userFacade,
        emailFacade: $this->emailFacade,
        translator: $this->translator,
        logger: $this->logger,
        emailLimiter: makePasswordResetLimiter('email', 2),
        ipLimiter: makePasswordResetLimiter('ip', 3),
    );
    $this->controller->setContainer($container);
});

it('renders password reset request form on GET request', function (): void {
    $this->form->allows('handleRequest');
    $this->form->allows('isSubmitted')->andReturn(false);

    $response = ($this->controller)(Request::create('/password-reset/request'));

    expect($response->getStatusCode())->toBe(200);
});

it('passes only a known notice to the template', function (array $query, ?string $expected): void {
    $this->form->allows('handleRequest');
    $this->form->allows('isSubmitted')->andReturn(false);

    ($this->controller)(Request::create('/password-reset/request', 'GET', $query));

    expect($this->renderedContext['notice']?->value)->toBe($expected);
})->with([
    'no key' => [[], null],
    'known key' => [['notice' => 'invalid_link'], 'invalid_link'],
    'unknown key' => [['notice' => 'other'], null],
    'array value' => [['notice' => ['invalid_link']], null],
]);

it('sends password reset email and redirects after valid form submission', function (): void {
    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->email = 'user@example.com';

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->userFacade->expects('createPasswordResetToken')->with('user@example.com')->andReturn('reset-token-abc');
    $this->emailFacade->expects('sendPasswordResetEmail')->with('user@example.com', 'reset-token-abc')->once();

    $response = ($this->controller)(Request::create('/password-reset/request', 'POST'));

    expect($response->getStatusCode())->toBe(302);
});

it('does not send email when user is not found and still redirects', function (): void {
    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->email = 'unknown@example.com';

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->userFacade->expects('createPasswordResetToken')->andReturn(null);
    $this->emailFacade->expects('sendPasswordResetEmail')->never();

    $response = ($this->controller)(Request::create('/password-reset/request', 'POST'));

    expect($response->getStatusCode())->toBe(302);
});

it('logs error and still redirects when email dispatch throws', function (): void {
    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->email = 'user@example.com';

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->userFacade->expects('createPasswordResetToken')->andReturn('reset-token-abc');
    $this->emailFacade->expects('sendPasswordResetEmail')->andThrow(
        new HandlerFailedException(
            new Envelope(new SendPasswordResetEmailMessage('user@example.com', 'reset-token-abc')),
            [new RuntimeException('SMTP error')],
        )
    );
    $this->logger->expects('error')->once();

    $response = ($this->controller)(Request::create('/password-reset/request', 'POST'));

    expect($response->getStatusCode())->toBe(302);
});

it('creates no token and still redirects once the limit for an address is reached', function (): void {
    $emails = ['user@example.com', 'User@Example.com', 'USER@example.com'];
    $this->form->allows('handleRequest')->andReturnUsing(function () use (&$emails) {
        $this->capturedDto->email = array_shift($emails);

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->userFacade->expects('createPasswordResetToken')->twice()->andReturn('reset-token-abc');
    $this->emailFacade->expects('sendPasswordResetEmail')->twice();

    foreach (range(1, 3) as $ignored) {
        $response = ($this->controller)(Request::create('/password-reset/request', 'POST'));

        expect($response->getStatusCode())->toBe(302);
    }
});

it('creates no token and still redirects once the limit for an IP address is reached', function (): void {
    $emails = ['one@example.com', 'two@example.com', 'three@example.com', 'four@example.com'];
    $this->form->allows('handleRequest')->andReturnUsing(function () use (&$emails) {
        $this->capturedDto->email = array_shift($emails);

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->userFacade->expects('createPasswordResetToken')->times(3)->andReturn(null);
    $this->emailFacade->expects('sendPasswordResetEmail')->never();

    foreach (range(1, 4) as $ignored) {
        $response = ($this->controller)(Request::create('/password-reset/request', 'POST'));

        expect($response->getStatusCode())->toBe(302);
    }
});
