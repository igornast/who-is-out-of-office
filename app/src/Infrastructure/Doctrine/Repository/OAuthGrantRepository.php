<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Repository;

use App\Infrastructure\Doctrine\Entity\OAuthClient;
use App\Infrastructure\Doctrine\Entity\OAuthGrant;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\OAuth\Repository\OAuthGrantRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthGrantDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/** @extends ServiceEntityRepository<OAuthGrant> */
class OAuthGrantRepository extends ServiceEntityRepository implements OAuthGrantRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthGrant::class);
    }

    /** @param list<OAuthScopeEnum> $scopes */
    public function upsert(string $userId, string $clientId, array $scopes, string $resource): OAuthGrantDTO
    {
        $em = $this->getEntityManager();
        $client = $em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
        if (!$client instanceof OAuthClient) {
            throw new \RuntimeException('OAuth client not found');
        }
        $grant = $this->findOneBy(['user' => Uuid::fromString($userId), 'oauthClient' => $client]);
        if (!$grant instanceof OAuthGrant) {
            /** @var User $user */
            $user = $em->getReference(User::class, Uuid::fromString($userId));
            $grant = new OAuthGrant(
                id: Uuid::uuid4(),
                scopes: array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, $scopes),
                resource: $resource,
                user: $user,
                oauthClient: $client,
            );
            $em->persist($grant);
        } else {
            $grant->scopes = array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, $scopes);
            $grant->resource = $resource;
        }
        $em->flush();

        return OAuthGrantDTO::fromEntity($grant);
    }

    public function findById(string $id): ?OAuthGrantDTO
    {
        $grant = $this->find(Uuid::fromString($id));

        return $grant instanceof OAuthGrant ? OAuthGrantDTO::fromEntity($grant) : null;
    }

    public function findForUser(string $userId): array
    {
        $grants = $this->createQueryBuilder('grant')
            ->join('grant.oauthClient', 'client')
            ->where('grant.user = :userId')
            ->setParameter('userId', Uuid::fromString($userId))
            ->orderBy('grant.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return array_map(static fn (OAuthGrant $grant): OAuthGrantDTO => OAuthGrantDTO::fromEntity($grant), $grants);
    }

    public function delete(string $grantId): void
    {
        $this->createQueryBuilder('grant')
            ->delete()
            ->where('grant.id = :id')
            ->setParameter('id', Uuid::fromString($grantId))
            ->getQuery()
            ->execute();
    }

    public function deleteAllForUser(string $userId): int
    {
        $count = $this->createQueryBuilder('grant')
            ->delete()
            ->where('grant.user = :userId')
            ->setParameter('userId', Uuid::fromString($userId))
            ->getQuery()
            ->execute();

        return $count;
    }

    public function deleteWithoutLiveTokens(\DateTimeImmutable $now): int
    {
        $count = (int) $this->getEntityManager()->getConnection()->executeStatement(<<<'SQL'
            DELETE FROM oauth_grant
            WHERE NOT EXISTS (
                SELECT 1 FROM oauth_access_token access_token
                WHERE access_token.oauth_grant_id = oauth_grant.id AND access_token.expires_at > :now
            )
            AND NOT EXISTS (
                SELECT 1 FROM oauth_refresh_token refresh_token
                WHERE refresh_token.oauth_grant_id = oauth_grant.id AND refresh_token.expires_at > :now
            )
        SQL, ['now' => $now->format('Y-m-d H:i:s')]);

        return $count;
    }

    public function touchLastUsed(string $grantId, \DateTimeImmutable $now): void
    {
        $this->createQueryBuilder('grant')
            ->update()
            ->set('grant.lastUsedAt', ':now')
            ->where('grant.id = :id')
            ->andWhere('grant.lastUsedAt IS NULL OR grant.lastUsedAt < :threshold')
            ->setParameter('id', Uuid::fromString($grantId))
            ->setParameter('now', $now)
            ->setParameter('threshold', $now->modify('-5 minutes'))
            ->getQuery()
            ->execute();
    }

    public function beginTransaction(): void
    {
        $this->getEntityManager()->beginTransaction();
    }

    public function commit(): void
    {
        $this->getEntityManager()->commit();
    }

    public function rollback(): void
    {
        $this->getEntityManager()->rollback();
    }
}
