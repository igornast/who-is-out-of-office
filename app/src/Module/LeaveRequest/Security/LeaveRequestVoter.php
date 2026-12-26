<?php

declare(strict_types=1);

namespace App\Module\LeaveRequest\Security;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\LeaveRequest\Service\LeaveRequestDecisionPolicy;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestPermission;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\RoleEnum;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, LeaveRequestDTO>
 */
class LeaveRequestVoter extends Voter
{
    public function __construct(
        private readonly LeaveRequestDecisionPolicy $decisionPolicy,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return null !== LeaveRequestPermission::tryFrom($attribute)
            && $subject instanceof LeaveRequestDTO;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (!$user instanceof User) {
            return false;
        }

        return match (LeaveRequestPermission::from($attribute)) {
            LeaveRequestPermission::Withdraw => $this->canWithdraw($user, $subject),
            LeaveRequestPermission::Manage => $this->canManage($user, $subject),
            LeaveRequestPermission::View => $this->canView($user, $subject),
            LeaveRequestPermission::ViewTeam => $this->canViewTeam($user, $subject),
        };
    }

    private function canWithdraw(User $user, LeaveRequestDTO $dto): bool
    {
        return $user->id->toString() === $dto->user->id;
    }

    private function canManage(User $user, LeaveRequestDTO $dto): bool
    {
        return $this->decisionPolicy->canDecide($user->id->toString(), $user->getRoles(), $dto);
    }

    private function canView(User $user, LeaveRequestDTO $dto): bool
    {
        if (in_array($dto->status, [LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved], true)) {
            return true;
        }

        return $user->id->toString() === $dto->user->id || $this->canViewTeam($user, $dto);
    }

    private function canViewTeam(User $user, LeaveRequestDTO $dto): bool
    {
        return in_array(RoleEnum::Admin->value, $user->getRoles(), true)
            || $user->id->toString() === $dto->user->managerId;
    }
}
