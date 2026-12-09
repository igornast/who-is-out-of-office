<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Repository;

use App\Infrastructure\Doctrine\Entity\OAuthClient;
use App\Module\OAuth\Repository\OAuthClientRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthClientDTO;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/** @extends ServiceEntityRepository<OAuthClient> */
class OAuthClientRepository extends ServiceEntityRepository implements OAuthClientRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthClient::class);
    }

    public function findByClientId(string $clientId): ?OAuthClientDTO
    {
        $entity = $this->findOneBy(['clientId' => $clientId]);

        return $entity instanceof OAuthClient ? OAuthClientDTO::fromEntity($entity) : null;
    }

    public function recordConsent(string $clientId, string $clientName, \DateTimeImmutable $at): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(<<<'SQL'
            INSERT INTO oauth_client (id, client_id, client_name, last_consented_at, created_at, updated_at)
            VALUES (:id, :clientId, :clientName, :at, :at, :at) AS new
            ON DUPLICATE KEY UPDATE client_name = new.client_name, last_consented_at = new.last_consented_at, updated_at = new.updated_at
        SQL, [
            'id' => Uuid::uuid4()->toString(),
            'clientId' => $clientId,
            'clientName' => $clientName,
            'at' => $at,
        ], ['at' => Types::DATETIME_IMMUTABLE]);
    }

    public function deleteWithoutGrantsConsentedBefore(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM oauth_client WHERE last_consented_at < :cutoff AND NOT EXISTS (SELECT 1 FROM oauth_grant g WHERE g.oauth_client_id = oauth_client.id)',
            ['cutoff' => $cutoff],
            ['cutoff' => Types::DATETIME_IMMUTABLE],
        );
    }
}
