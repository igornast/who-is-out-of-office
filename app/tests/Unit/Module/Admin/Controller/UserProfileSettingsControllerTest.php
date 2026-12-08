<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\HolidayCalendar;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\Controller\UserProfileSettingsController;
use App\Tests\_fixtures\ProfilePhotoFixture;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\HolidayFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Service\Ical\IcalSubscriptionUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

beforeEach(function (): void {
    $this->em = mock(EntityManagerInterface::class);
    $this->userFacade = mock(UserFacadeInterface::class);
    $this->icalUrlGenerator = mock(IcalSubscriptionUrlGenerator::class);
    $this->icalUrlGenerator->allows('generateForUser')->andReturn('https://example.com/cal.ics');
    $this->translator = mock(TranslatorInterface::class);
    $this->translator->allows('trans')->andReturnUsing(fn (string $id) => $id);
    $this->holidayFacade = mock(HolidayFacadeInterface::class);
    $this->holidayFacade->allows('getSubdivisionsGroupedByCalendar')->andReturn([]);
    $this->appSettingsFacade = mock(AppSettingsFacadeInterface::class);
    $this->appSettingsFacade->allows('isSlackStatusSyncEnabled')->andReturn(false);

    $this->user = new User(
        id: Uuid::uuid4(),
        firstName: 'John',
        lastName: 'Doe',
        email: 'john@whoisooo.app',
        password: 'hashed',
        workingDays: [1, 2, 3, 4, 5],
        isEmailNotificationsEnabled: false,
    );

    $token = mock(TokenInterface::class);
    $token->allows('getUser')->andReturn($this->user);

    $tokenStorage = mock(TokenStorageInterface::class);
    $tokenStorage->allows('getToken')->andReturn($token);

    $this->authChecker = mock(AuthorizationCheckerInterface::class);

    $this->form = mock(FormInterface::class);
    $this->form->allows('createView')->andReturn(mock(FormView::class));

    $formFactory = mock(FormFactoryInterface::class);
    $formFactory->allows('create')->andReturnUsing(function (string $type, mixed $data = null, array $options = []) {
        $this->capturedDto = $data;
        $this->capturedOptions = $options;

        return $this->form;
    });

    $urlGenerator = mock(UrlGeneratorInterface::class);
    $urlGenerator->allows('generate')->andReturn('/app/user/profile');

    $flashBag = mock(FlashBagInterface::class);
    $flashBag->allows('add');
    $session = mock(Session::class);
    $session->allows('getFlashBag')->andReturn($flashBag);

    $requestStack = new RequestStack();
    $request = Request::create('/app/user/profile');
    $request->setSession($session);
    $requestStack->push($request);

    $container = mock(ContainerInterface::class);
    $container->allows('has')->with('serializer')->andReturn(false);
    $container->allows('has')->andReturn(true);
    $container->allows('get')->with('security.authorization_checker')->andReturn($this->authChecker);
    $container->allows('get')->with('security.token_storage')->andReturn($tokenStorage);
    $container->allows('get')->with('form.factory')->andReturn($formFactory);
    $container->allows('get')->with('router')->andReturn($urlGenerator);
    $container->allows('get')->with('request_stack')->andReturn($requestStack);
    $this->container = $container;
    $this->renderedContext = [];
    $this->twig = mock(Environment::class);
    $this->twig->allows('render')->andReturnUsing(function (string $name, array $context): string {
        $this->renderedContext = $context;

        return '';
    });
    $container->allows('get')->with('twig')->andReturn($this->twig);

    $this->controller = new UserProfileSettingsController(
        profileImagesBasePath: 'uploads/profile_images',
        slackEnabled: true,
        em: $this->em,
        userFacade: $this->userFacade,
        holidayFacade: $this->holidayFacade,
        appSettingsFacade: $this->appSettingsFacade,
        icalSubscriptionUrlGenerator: $this->icalUrlGenerator,
        translator: $this->translator,
    );
    $this->controller->setContainer($container);
});

afterEach(function (): void {
    ProfilePhotoFixture::cleanup();
});

it('maps isEmailNotificationsEnabled from DTO to entity on form submit', function (): void {
    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->isEmailNotificationsEnabled = true;

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);

    $this->em->expects('persist')->once();
    $this->em->expects('flush')->once();

    ($this->controller)(Request::create('/app/user/profile', 'POST'));

    expect($this->user->isEmailNotificationsEnabled)->toBeTrue();
});

it('stores a new photo through the user facade before deleting the old one', function (): void {
    $this->user->profileImageUrl = 'old.jpg';
    $photoPath = ProfilePhotoFixture::jpeg(10, 10);
    $uploadedFile = new UploadedFile($photoPath, 'me.jpg', 'image/jpeg', null, true);
    $storedFilename = null;

    $this->form->allows('handleRequest')->andReturnUsing(function () use ($uploadedFile) {
        $this->capturedDto->profileImageFile = $uploadedFile;

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);

    $this->userFacade->expects('storeProfileImage')
        ->once()
        ->with($photoPath, Mockery::on(function (string $filename) use (&$storedFilename): bool {
            $storedFilename = $filename;

            return 1 === preg_match('/^[0-9a-f]{32}\.jpg$/', $filename);
        }))
        ->ordered();
    $this->userFacade->expects('deleteOldProfileImage')
        ->once()
        ->with('old.jpg')
        ->ordered();
    $this->em->expects('persist')->once();
    $this->em->expects('flush')->once();

    ($this->controller)(Request::create('/app/user/profile', 'POST'));

    expect($storedFilename)->toMatch('/^[0-9a-f]{32}\.jpg$/')
        ->and($this->user->profileImageUrl)->toBe($storedFilename);
});

it('maps subdivisionCode from DTO to entity on form submit', function (): void {
    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->holidayCalendar = new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany');
        $this->capturedDto->subdivisionCode = 'DE-BY';

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);

    $this->em->expects('persist')->once();
    $this->em->expects('flush')->once();

    expect($this->user->subdivisionCode)->toBeNull();

    ($this->controller)(Request::create('/app/user/profile', 'POST'));

    expect($this->user->subdivisionCode)->toBe('DE-BY');
});

it('clears subdivisionCode when the holiday calendar is emptied', function (): void {
    $this->user->holidayCalendar = new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany');
    $this->user->subdivisionCode = 'DE-BY';

    $this->form->allows('handleRequest')->andReturnUsing(function () {
        $this->capturedDto->holidayCalendar = null;

        return $this->form;
    });
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(true);

    $this->em->expects('persist')->once();
    $this->em->expects('flush')->once();

    ($this->controller)(Request::create('/app/user/profile', 'POST'));

    expect($this->user->holidayCalendar)->toBeNull()
        ->and($this->user->subdivisionCode)->toBeNull();
});

it('answers 422 when the submitted form is invalid', function (): void {
    $this->form->allows('handleRequest')->andReturnSelf();
    $this->form->allows('isSubmitted')->andReturn(true);
    $this->form->allows('isValid')->andReturn(false);
    $this->em->expects('flush')->never();

    $response = ($this->controller)(Request::create('/app/user/profile', 'POST'));

    expect($response->getStatusCode())->toBe(422)
        ->and($this->renderedContext['form'])->toBeInstanceOf(FormView::class);
});

it('passes the current holiday calendar to the profile form', function (): void {
    $this->user->holidayCalendar = new HolidayCalendar(id: Uuid::uuid4(), countryCode: 'DE', countryName: 'Germany', isActive: false);
    $this->form->allows('handleRequest')->andReturnSelf();
    $this->form->allows('isSubmitted')->andReturn(false);

    ($this->controller)(Request::create('/app/user/profile'));

    expect($this->capturedOptions)->toHaveKey('current_holiday_calendar')
        ->and($this->capturedOptions['current_holiday_calendar'])->toBe($this->user->holidayCalendar);
});

it('passes the Slack enabled option to the profile form', function (): void {
    $this->controller = new UserProfileSettingsController(
        profileImagesBasePath: 'uploads/profile_images',
        slackEnabled: false,
        em: $this->em,
        userFacade: $this->userFacade,
        holidayFacade: $this->holidayFacade,
        appSettingsFacade: $this->appSettingsFacade,
        icalSubscriptionUrlGenerator: $this->icalUrlGenerator,
        translator: $this->translator,
    );
    $this->controller->setContainer($this->container);
    $this->form->allows('handleRequest')->andReturnSelf();
    $this->form->allows('isSubmitted')->andReturn(false);

    ($this->controller)(Request::create('/app/user/profile'));

    expect($this->capturedOptions)->toHaveKey('slack_enabled')
        ->and($this->capturedOptions['slack_enabled'])->toBeFalse();
});
