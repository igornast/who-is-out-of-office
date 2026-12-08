<?php

declare(strict_types=1);

namespace App\Module\Admin\Controller;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\Admin\DTO\UserProfileDTO;
use App\Module\Admin\Form\UserProfileType;
use App\Shared\DTO\UserDTO;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\HolidayFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Service\Ical\IcalSubscriptionUrlGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_USER')]
#[Route('/app/user/profile', name: 'app_user_profile')]
class UserProfileSettingsController extends AbstractController
{
    public function __construct(
        #[Autowire('%profile_images_base_path%')]
        private readonly string $profileImagesBasePath,
        #[Autowire(param: 'slack.enabled')]
        private readonly bool $slackEnabled,
        private readonly EntityManagerInterface $em,
        private readonly UserFacadeInterface $userFacade,
        private readonly HolidayFacadeInterface $holidayFacade,
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
        private readonly IcalSubscriptionUrlGenerator $icalSubscriptionUrlGenerator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $dto = UserProfileDTO::fromUser($user);
        $form = $this->createForm(UserProfileType::class, $dto, [
            'current_holiday_calendar' => $user->holidayCalendar,
            'slack_enabled' => $this->slackEnabled,
        ]);

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if ($dto->isRemoveProfileImageRequested()) {
                $this->userFacade->deleteOldProfileImage($user->profileImageUrl);
                $user->profileImageUrl = null;
            }

            if ($dto->profileImageFile instanceof UploadedFile) {
                $newFilename = sprintf('%s.%s', bin2hex(random_bytes(16)), $dto->profileImageFile->guessExtension());
                $this->userFacade->storeProfileImage($dto->profileImageFile->getPathname(), $newFilename);
                $this->userFacade->deleteOldProfileImage($user->profileImageUrl);
                $user->profileImageUrl = $newFilename;
            }

            $user->firstName = $dto->firstName;
            $user->lastName = $dto->lastName;
            $user->workingDays = $dto->workingDays;
            $user->holidayCalendar = $dto->holidayCalendar;
            $user->subdivisionCode = $dto->subdivisionCodeForSelectedCalendar();
            $user->birthDate = $dto->birthDate;
            $user->hasCelebrateWorkAnniversary = $dto->hasCelebrateWorkAnniversary;
            $user->isEmailNotificationsEnabled = $dto->isEmailNotificationsEnabled;

            $this->em->persist($user);
            $this->em->flush();

            $this->addFlash('success', $this->translator->trans('crud.user_profile.flash.updated', domain: 'admin'));

            return $this->redirectToRoute('app_user_profile');
        }

        return $this->render('@AppAdmin/user/profile_edit.html.twig', [
            'form' => $form,
            'profile_images_base_path' => $this->profileImagesBasePath,
            'calendar_subscription_url' => $this->icalSubscriptionUrlGenerator->generateForUser(UserDTO::fromEntity($user)),
            'slack_connected' => null !== $user->slackIntegration,
            'slack_member_id' => $user->slackIntegration?->slackMemberId,
            'slack_status_sync_enabled' => $user->slackIntegration->slackStatusSyncEnabled ?? true,
            'slack_status_sync_feature_enabled' => $this->appSettingsFacade->isSlackStatusSyncEnabled(),
            'subdivisions_by_calendar' => $this->holidayFacade->getSubdivisionsGroupedByCalendar(),
        ]);
    }
}
