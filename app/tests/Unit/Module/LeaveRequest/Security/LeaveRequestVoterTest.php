<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\LeaveRequest\Security\LeaveRequestVoter;
use App\Module\LeaveRequest\Service\LeaveRequestDecisionPolicy;
use App\Shared\DTO\LeaveRequest\LeaveRequestDTO;
use App\Shared\Enum\LeaveRequestPermission;
use App\Shared\Enum\LeaveRequestStatusEnum;
use App\Shared\Enum\RoleEnum;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

function createToken(User $user): TokenInterface
{
    $token = mock(TokenInterface::class);
    $token->allows('getUser')->andReturn($user);

    return $token;
}

function createUser(string $id, array $roles = [RoleEnum::User->value]): User
{
    return new User(
        id: Uuid::fromString($id),
        firstName: 'Test',
        lastName: 'User',
        email: 'test@whoisooo.app',
        password: 'password',
        roles: $roles,
        workingDays: [1, 2, 3, 4, 5],
    );
}

function voterLeaveRequest(LeaveRequestStatusEnum $status, string $viewerId, bool $isOwner = false, bool $isManager = false): LeaveRequestDTO
{
    return LeaveRequestDTOFixture::create([
        'status' => $status,
        'user' => UserDTOFixture::create([
            'id' => $isOwner ? $viewerId : Uuid::uuid4()->toString(),
            'managerId' => $isManager ? $viewerId : Uuid::uuid4()->toString(),
        ]),
    ]);
}

beforeEach(function (): void {
    $this->voter = new LeaveRequestVoter(new LeaveRequestDecisionPolicy());
});

describe('supports', function (): void {
    it('abstains on unsupported attributes', function (): void {
        $userId = Uuid::uuid4()->toString();
        $user = createUser($userId);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'user' => UserDTOFixture::create(['id' => $userId]),
        ]);

        $result = $this->voter->vote(createToken($user), $leaveRequest, ['UNSUPPORTED']);

        expect($result)->toBe(VoterInterface::ACCESS_ABSTAIN);
    });

    it('abstains on non-LeaveRequestDTO subjects', function (): void {
        $user = createUser(Uuid::uuid4()->toString());

        $result = $this->voter->vote(createToken($user), new stdClass(), [LeaveRequestPermission::Withdraw->value]);

        expect($result)->toBe(VoterInterface::ACCESS_ABSTAIN);
    });

    it('abstains when subject is null', function (): void {
        $user = createUser(Uuid::uuid4()->toString());

        $result = $this->voter->vote(createToken($user), null, [LeaveRequestPermission::Withdraw->value]);

        expect($result)->toBe(VoterInterface::ACCESS_ABSTAIN);
    });
});

describe('WITHDRAW', function (): void {
    it('grants access when current user is the owner', function (): void {
        $userId = Uuid::uuid4()->toString();
        $user = createUser($userId);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'user' => UserDTOFixture::create(['id' => $userId]),
        ]);

        $result = $this->voter->vote(createToken($user), $leaveRequest, [LeaveRequestPermission::Withdraw->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    });

    it('denies access when current user is not the owner', function (): void {
        $user = createUser(Uuid::uuid4()->toString());
        $leaveRequest = LeaveRequestDTOFixture::create([
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $result = $this->voter->vote(createToken($user), $leaveRequest, [LeaveRequestPermission::Withdraw->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('denies access when token user is not a User entity', function (): void {
        $token = mock(TokenInterface::class);
        $token->allows('getUser')->andReturn(null);

        $leaveRequest = LeaveRequestDTOFixture::create();

        $result = $this->voter->vote($token, $leaveRequest, [LeaveRequestPermission::Withdraw->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });
});

describe('MANAGE', function (): void {
    it('grants access for admin managing another users request', function (): void {
        $adminId = Uuid::uuid4()->toString();
        $admin = createUser($adminId, [RoleEnum::Admin->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $result = $this->voter->vote(createToken($admin), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    });

    it('grants access for manager managing direct report request', function (): void {
        $managerId = Uuid::uuid4()->toString();
        $manager = createUser($managerId, [RoleEnum::Manager->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => $managerId,
            ]),
        ]);

        $result = $this->voter->vote(createToken($manager), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    });

    it('denies access for manager managing non-direct-report request', function (): void {
        $managerId = Uuid::uuid4()->toString();
        $manager = createUser($managerId, [RoleEnum::Manager->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => Uuid::uuid4()->toString(),
            ]),
        ]);

        $result = $this->voter->vote(createToken($manager), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('denies access when trying to manage own request as admin', function (): void {
        $userId = Uuid::uuid4()->toString();
        $admin = createUser($userId, [RoleEnum::Admin->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $userId]),
        ]);

        $result = $this->voter->vote(createToken($admin), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('denies access when trying to manage own request as manager', function (): void {
        $userId = Uuid::uuid4()->toString();
        $manager = createUser($userId, [RoleEnum::Manager->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => $userId, 'managerId' => $userId]),
        ]);

        $result = $this->voter->vote(createToken($manager), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('denies access for regular user', function (): void {
        $user = createUser(Uuid::uuid4()->toString());
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create(['id' => Uuid::uuid4()->toString()]),
        ]);

        $result = $this->voter->vote(createToken($user), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('denies access when token user is not a User entity', function (): void {
        $token = mock(TokenInterface::class);
        $token->allows('getUser')->andReturn(null);

        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
        ]);

        $result = $this->voter->vote($token, $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    });

    it('grants access for user with both admin and manager roles', function (): void {
        $userId = Uuid::uuid4()->toString();
        $user = createUser($userId, [RoleEnum::Admin->value, RoleEnum::Manager->value, RoleEnum::User->value]);
        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
            'user' => UserDTOFixture::create([
                'id' => Uuid::uuid4()->toString(),
                'managerId' => Uuid::uuid4()->toString(),
            ]),
        ]);

        $result = $this->voter->vote(createToken($user), $leaveRequest, [LeaveRequestPermission::Manage->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    });
});

describe('VIEW', function (): void {
    it('grants access to an open request for an unrelated user', function (LeaveRequestStatusEnum $status): void {
        $userId = Uuid::uuid4()->toString();
        $leaveRequest = voterLeaveRequest($status, $userId);

        $result = $this->voter->vote(createToken(createUser($userId)), $leaveRequest, [LeaveRequestPermission::View->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    })->with([LeaveRequestStatusEnum::Pending, LeaveRequestStatusEnum::Approved]);

    it('denies access to a closed request for people it does not concern', function (LeaveRequestStatusEnum $status, array $roles): void {
        $userId = Uuid::uuid4()->toString();
        $leaveRequest = voterLeaveRequest($status, $userId);

        $result = $this->voter->vote(createToken(createUser($userId, $roles)), $leaveRequest, [LeaveRequestPermission::View->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    })
        ->with([LeaveRequestStatusEnum::Rejected, LeaveRequestStatusEnum::Withdrawn, LeaveRequestStatusEnum::Cancelled])
        ->with([
            'unrelated user' => [[RoleEnum::User->value]],
            'another manager' => [[RoleEnum::Manager->value]],
        ]);

    it('grants access to a closed request for people it concerns', function (LeaveRequestStatusEnum $status, array $roles, bool $isOwner, bool $isManager): void {
        $userId = Uuid::uuid4()->toString();
        $leaveRequest = voterLeaveRequest($status, $userId, $isOwner, $isManager);

        $result = $this->voter->vote(createToken(createUser($userId, $roles)), $leaveRequest, [LeaveRequestPermission::View->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    })
        ->with([LeaveRequestStatusEnum::Rejected, LeaveRequestStatusEnum::Withdrawn, LeaveRequestStatusEnum::Cancelled])
        ->with([
            'owner' => [[RoleEnum::User->value], true, false],
            'manager' => [[RoleEnum::Manager->value], false, true],
            'manager without the Manager role' => [[RoleEnum::User->value], false, true],
            'admin' => [[RoleEnum::Admin->value], false, false],
        ]);
});

describe('VIEW_TEAM', function (): void {
    it('grants access for requests on the team list', function (array $roles, bool $isOwner, bool $isManager): void {
        $userId = Uuid::uuid4()->toString();
        $leaveRequest = voterLeaveRequest(LeaveRequestStatusEnum::Rejected, $userId, $isOwner, $isManager);

        $result = $this->voter->vote(createToken(createUser($userId, $roles)), $leaveRequest, [LeaveRequestPermission::ViewTeam->value]);

        expect($result)->toBe(VoterInterface::ACCESS_GRANTED);
    })->with([
        'admin' => [[RoleEnum::Admin->value], false, false],
        'admin on their own request' => [[RoleEnum::Admin->value], true, false],
        'direct manager' => [[RoleEnum::Manager->value], false, true],
    ]);

    it('denies access for requests outside the team list', function (array $roles, bool $isOwner): void {
        $userId = Uuid::uuid4()->toString();
        $leaveRequest = voterLeaveRequest(LeaveRequestStatusEnum::Pending, $userId, $isOwner);

        $result = $this->voter->vote(createToken(createUser($userId, $roles)), $leaveRequest, [LeaveRequestPermission::ViewTeam->value]);

        expect($result)->toBe(VoterInterface::ACCESS_DENIED);
    })->with([
        'another manager' => [[RoleEnum::Manager->value], false],
        'manager on their own request' => [[RoleEnum::Manager->value], true],
        'the employee' => [[RoleEnum::User->value], true],
    ]);
});

describe('VIEW and VIEW_TEAM', function (): void {
    it('denies access when token user is not a User entity', function (): void {
        $token = mock(TokenInterface::class);
        $token->allows('getUser')->andReturn(null);

        $leaveRequest = LeaveRequestDTOFixture::create([
            'status' => LeaveRequestStatusEnum::Pending,
        ]);

        expect($this->voter->vote($token, $leaveRequest, [LeaveRequestPermission::View->value]))->toBe(VoterInterface::ACCESS_DENIED)
            ->and($this->voter->vote($token, $leaveRequest, [LeaveRequestPermission::ViewTeam->value]))->toBe(VoterInterface::ACCESS_DENIED);
    });
});
