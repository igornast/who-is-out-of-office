<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\User;
use App\Infrastructure\Email\UseCase\Command\SendLeaveRequestPendingApprovalEmailCommandHandler;
use App\Tests\_fixtures\Shared\DTO\LeaveRequest\LeaveRequestDTOFixture;
use App\Tests\_fixtures\Shared\DTO\UserDTOFixture;
use Doctrine\ORM\EntityManagerInterface;

it('links the manager to the request under Team Leave Requests', function (): void {
    static::bootKernel();
    $container = static::getContainer();
    $manager = $container->get(EntityManagerInterface::class)->getRepository(User::class)
        ->findOneBy(['email' => 'elena.novak@whoisooo.app']);
    $leaveRequestDTO = LeaveRequestDTOFixture::create([
        'user' => UserDTOFixture::create(['managerId' => $manager->id->toString()]),
    ]);

    $container->get(SendLeaveRequestPendingApprovalEmailCommandHandler::class)->handle($leaveRequestDTO);

    static::assertEmailCount(1);
    expect(static::getMailerMessage(0)->getHtmlBody())->toContain(sprintf(
        'href="https://whoisooo.test/app/dashboard/team/leave-requests/%s"',
        $leaveRequestDTO->id->toString(),
    ));
});
