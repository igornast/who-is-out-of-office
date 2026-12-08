<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\SlackAdminToken;
use App\Infrastructure\Doctrine\Repository\SlackAdminTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

beforeEach(function (): void {
    static::bootKernel();
    $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $this->repository = static::getContainer()->get(SlackAdminTokenRepository::class);
});

afterEach(function (): void {
    static::ensureKernelShutdown();
});

it('checks whether an admin token exists without decrypting it', function (): void {
    expect($this->repository->hasToken())->toBeFalse();

    $token = new SlackAdminToken(
        id: Uuid::uuid4(),
        encryptedToken: 'not-decryptable',
        slackUserId: 'U-TEST-REPOSITORY',
    );
    $this->entityManager->persist($token);
    $this->entityManager->flush();

    try {
        expect($this->repository->hasToken())->toBeTrue();
    } finally {
        $cleanupEntityManager = static::getContainer()->get(EntityManagerInterface::class);
        $cleanupToken = $cleanupEntityManager->find(SlackAdminToken::class, $token->id);

        if ($cleanupToken instanceof SlackAdminToken) {
            $cleanupEntityManager->remove($cleanupToken);
            $cleanupEntityManager->flush();
        }

        expect($cleanupEntityManager->find(SlackAdminToken::class, $token->id))->toBeNull();
    }
});
