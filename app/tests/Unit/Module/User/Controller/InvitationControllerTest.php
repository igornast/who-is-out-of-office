<?php

declare(strict_types=1);

use App\Module\User\Controller\InvitationController;
use App\Module\User\DTO\UserInvitationRequestDTO;
use App\Module\User\Repository\InvitationRepositoryInterface;
use App\Shared\DTO\InvitationDTO;
use App\Shared\Facade\UserFacadeInterface;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Psr\Container\ContainerInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

beforeEach(function (): void {
    $this->invitationRepository = mock(InvitationRepositoryInterface::class);
    $this->userFacade = mock(UserFacadeInterface::class);
    $this->translator = mock(TranslatorInterface::class);
    $this->translator->allows('trans')->andReturnUsing(fn (string $id): string => $id);

    $this->form = mock(FormInterface::class);
    $this->form->allows('createView')->andReturn(mock(FormView::class));

    $formFactory = mock(FormFactoryInterface::class);
    $formFactory->allows('create')->andReturnUsing(function (string $type, mixed $data = null, array $options = []) {
        $this->capturedOptions = $options;

        return $this->form;
    });

    $urlGenerator = mock(UrlGeneratorInterface::class);
    $urlGenerator->allows('generate')->andReturnUsing(
        fn (string $name, array $parameters = []): string => sprintf('/generated/%s%s', $name, [] === $parameters ? '' : sprintf('?%s', http_build_query($parameters))),
    );

    $this->flashes = [];
    $flashBag = mock(FlashBagInterface::class);
    $flashBag->allows('add')->andReturnUsing(function (string $type, mixed $message): void {
        $this->flashes[] = [$type, $message];
    });
    $session = mock(Session::class);
    $session->allows('getFlashBag')->andReturn($flashBag);
    $requestStack = new RequestStack();
    $req = Request::create('/invitation/some-token');
    $req->setSession($session);
    $requestStack->push($req);

    $twig = mock(Twig\Environment::class);
    $twig->allows('render')->andReturn('<html></html>');

    $this->tokenStorage = mock(TokenStorageInterface::class);
    $this->tokenStorage->allows('getToken')->andReturn(null);

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('form.factory')->andReturn($formFactory);
    $container->allows('get')->with('router')->andReturn($urlGenerator);
    $container->allows('get')->with('request_stack')->andReturn($requestStack);
    $container->allows('get')->with('twig')->andReturn($twig);
    $container->allows('get')->with('security.token_storage')->andReturn($this->tokenStorage);

    $this->container = $container;
    $this->controller = new InvitationController(
        invitationRepository: $this->invitationRepository,
        slackEnabled: true,
        userFacade: $this->userFacade,
        translator: $this->translator,
    );
    $this->controller->setContainer($container);
});

function buildInvitationDTO(): InvitationDTO
{
    return new InvitationDTO(
        id: 'invitation-id',
        token: 'some-token',
        user: UserDTOFixture::create(),
        createdAt: new DateTimeImmutable(),
    );
}

it('redirects a missing invitation token to the login page with a notice and no flash', function (string $method): void {
    $this->invitationRepository->expects('findOneByToken')->with('invalid-token')->andReturn(null);
    $this->form->expects('handleRequest')->never();
    $this->userFacade->expects('acceptUserInvitation')->never();

    $response = ($this->controller)('invalid-token', Request::create('/invitation/invalid-token', $method));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/generated/app_login?notice=invalid_invitation')
        ->and($this->flashes)->toBe([]);
})->with(['GET' => ['GET'], 'POST' => ['POST']]);

it('renders invitation form on GET request', function (): void {
    $this->invitationRepository->expects('findOneByToken')->andReturn(buildInvitationDTO());
    $this->form->allows('handleRequest');
    $this->form->allows('isSubmitted')->andReturn(false);

    $response = ($this->controller)('some-token', Request::create('/invitation/some-token'));

    expect($response->getStatusCode())->toBe(200);
});

it('redirects an already-authenticated user to the dashboard without touching the invitation', function (): void {
    $authenticatedUser = mock(UserInterface::class);
    $token = mock(TokenInterface::class);
    $token->allows('getUser')->andReturn($authenticatedUser);

    $tokenStorage = mock(TokenStorageInterface::class);
    $tokenStorage->expects('getToken')->andReturn($token);

    $urlGenerator = mock(UrlGeneratorInterface::class);
    $urlGenerator->expects('generate')->with('app_dashboard', [], 1)->andReturn('/app/dashboard');

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('router')->andReturn($urlGenerator);
    $container->allows('get')->with('security.token_storage')->andReturn($tokenStorage);

    $this->invitationRepository->expects('findOneByToken')->never();
    $this->userFacade->expects('acceptUserInvitation')->never();

    $controller = new InvitationController(
        invitationRepository: $this->invitationRepository,
        slackEnabled: true,
        userFacade: $this->userFacade,
        translator: $this->translator,
    );
    $controller->setContainer($container);

    $response = ($controller)('some-token', Request::create('/invitation/some-token'));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('/app/dashboard');
});

it('accepts invitation and redirects to dashboard after valid form submission', function (): void {
    $invitationDTO = buildInvitationDTO();
    $invitationRequestDTO = new UserInvitationRequestDTO('Jane', 'Smith', 'password123');

    $this->invitationRepository->expects('findOneByToken')->andReturn($invitationDTO);
    $this->form->allows('handleRequest');
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);
    $this->form->allows('getData')->andReturn($invitationRequestDTO);
    $this->userFacade->expects('acceptUserInvitation')->with($invitationRequestDTO, $invitationDTO)->once();

    $response = ($this->controller)('some-token', Request::create('/invitation/some-token', 'POST'));

    expect($response->getStatusCode())->toBe(302)
        ->and($this->flashes)->toBe([['success', 'invitation.flash.activated']]);
});

it('passes the Slack enabled option to the invitation form', function (): void {
    $this->invitationRepository->expects('findOneByToken')->andReturn(buildInvitationDTO());
    $this->form->allows('handleRequest');
    $this->form->allows('isSubmitted')->andReturn(false);

    $this->controller = new InvitationController(
        invitationRepository: $this->invitationRepository,
        slackEnabled: false,
        userFacade: $this->userFacade,
        translator: $this->translator,
    );
    $this->controller->setContainer($this->container);

    $response = ($this->controller)('some-token', Request::create('/invitation/some-token'));

    expect($response->getStatusCode())->toBe(200)
        ->and($this->capturedOptions)->toHaveKey('slack_enabled')
        ->and($this->capturedOptions['slack_enabled'])->toBeFalse();
});
