<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Repository;

use App\Infrastructure\Doctrine\Entity\OAuthAccessToken;
use App\Infrastructure\Doctrine\Entity\OAuthGrant;
use App\Infrastructure\Doctrine\Entity\OAuthRefreshToken;
use App\Module\OAuth\Repository\OAuthTokenRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthAccessTokenDTO;
use App\Shared\DTO\OAuth\OAuthRefreshTokenDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/** @extends ServiceEntityRepository<OAuthAccessToken> */
class OAuthTokenRepository extends ServiceEntityRepository implements OAuthTokenRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAccessToken::class);
    }

    /** @param list<OAuthScopeEnum> $scopes */
    public function saveAccessToken(string $grantId, string $tokenHash, array $scopes, \DateTimeImmutable $expiresAt): void
    {
        $em = $this->getEntityManager();
        /** @var OAuthGrant $grant */
        $grant = $em->getReference(OAuthGrant::class, Uuid::fromString($grantId));
        $em->persist(new OAuthAccessToken(Uuid::uuid4(), $tokenHash, array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, $scopes), $expiresAt, $grant));
        $em->flush();
    }

    /** @param list<OAuthScopeEnum> $scopes */
    public function saveRefreshToken(string $grantId, string $tokenHash, array $scopes, \DateTimeImmutable $expiresAt): void
    {
        $em = $this->getEntityManager();
        /** @var OAuthGrant $grant */
        $grant = $em->getReference(OAuthGrant::class, Uuid::fromString($grantId));
        $em->persist(new OAuthRefreshToken(Uuid::uuid4(), $tokenHash, array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, $scopes), $expiresAt, $grant));
        $em->flush();
    }

    public function deleteTokensForGrant(string $grantId): void
    {
        $grantUuid = Uuid::fromString($grantId);
        $this->createQueryBuilder('access')->delete()->where('access.oauthGrant = :grantId')->setParameter('grantId', $grantUuid)->getQuery()->execute();
        $this->getEntityManager()->createQuery('DELETE FROM App\\Infrastructure\\Doctrine\\Entity\\OAuthRefreshToken refresh WHERE refresh.oauthGrant = :grantId')->setParameter('grantId', $grantUuid)->execute();
    }

    public function deleteAccessTokensForGrant(string $grantId): void
    {
        $this->createQueryBuilder('access')
            ->delete()
            ->where('access.oauthGrant = :grantId')
            ->setParameter('grantId', Uuid::fromString($grantId))
            ->getQuery()
            ->execute();
    }

    public function findAccessTokenByHash(string $tokenHash): ?OAuthAccessTokenDTO
    {
        $token = $this->createQueryBuilder('access')
            ->join('access.oauthGrant', 'grant')
            ->join('grant.oauthClient', 'client')
            ->join('grant.user', 'user')
            ->addSelect('grant', 'client', 'user')
            ->where('access.tokenHash = :tokenHash')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->getOneOrNullResult();

        return $token instanceof OAuthAccessToken ? OAuthAccessTokenDTO::fromEntity($token) : null;
    }

    public function findRefreshTokenByHashForUpdate(string $tokenHash): ?OAuthRefreshTokenDTO
    {
        $token = $this->getEntityManager()->getRepository(OAuthRefreshToken::class)
            ->createQueryBuilder('refresh')
            ->where('refresh.tokenHash = :tokenHash')
            ->setParameter('tokenHash', $tokenHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        if (!$token instanceof OAuthRefreshToken) {
            return null;
        }

        return OAuthRefreshTokenDTO::fromEntity($token);
    }

    public function findGrantIdByTokenHash(string $tokenHash): ?string
    {
        $grantId = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT oauth_grant_id FROM oauth_access_token WHERE token_hash = :hash UNION ALL SELECT oauth_grant_id FROM oauth_refresh_token WHERE token_hash = :hash LIMIT 1',
            ['hash' => $tokenHash],
        );

        return false === $grantId ? null : (string) $grantId;
    }

    public function markRefreshTokenRotated(string $id, \DateTimeImmutable $at): void
    {
        $token = $this->getEntityManager()->getRepository(OAuthRefreshToken::class)->find(Uuid::fromString($id));
        if ($token instanceof OAuthRefreshToken) {
            $token->rotatedAt = $at;
            $this->getEntityManager()->flush();
        }
    }

    public function deleteExpired(\DateTimeImmutable $now): int
    {
        $count = $this->createQueryBuilder('access')->delete()->where('access.expiresAt < :now')->setParameter('now', $now)->getQuery()->execute();
        $count += $this->getEntityManager()->createQuery('DELETE FROM App\\Infrastructure\\Doctrine\\Entity\\OAuthRefreshToken refresh WHERE refresh.expiresAt < :cutoff')->setParameter('cutoff', $now->modify('-1 day'))->execute();

        return $count;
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
