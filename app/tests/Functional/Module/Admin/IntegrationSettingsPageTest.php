<?php

declare(strict_types=1);

use App\Infrastructure\Doctrine\Entity\SlackAdminToken;
use App\Infrastructure\Doctrine\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

it('renders the integrations page when the stored admin token cannot be decrypted', function (): void {
    $entityManager = static::getContainer()->get(EntityManagerInterface::class);
    $token = new SlackAdminToken(
        id: Uuid::uuid4(),
        encryptedToken: 'not-decryptable',
        slackUserId: 'U-TEST-INTEGRATIONS',
    );
    $tokenId = $token->id;
    $entityManager->persist($token);
    $entityManager->flush();

    try {
        $client = static::createClient();
        $admin = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)
            ->findOneBy(['email' => 'admin@whoisooo.app']);
        $client->loginUser($admin);

        $client->request('GET', '/app/settings/integrations');

        expect($client->getResponse()->getStatusCode())->toBe(200);
    } finally {
        $cleanupEntityManager = static::getContainer()->get(EntityManagerInterface::class);
        $cleanupToken = $cleanupEntityManager->find(SlackAdminToken::class, $tokenId);

        if ($cleanupToken instanceof SlackAdminToken) {
            $cleanupEntityManager->remove($cleanupToken);
            $cleanupEntityManager->flush();
        }

        expect($cleanupEntityManager->find(SlackAdminToken::class, $tokenId))->toBeNull();
    }
});
