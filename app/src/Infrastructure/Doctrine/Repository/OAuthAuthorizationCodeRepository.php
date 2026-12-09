<?php

declare(strict_types=1);

namespace App\Infrastructure\Doctrine\Repository;

use App\Infrastructure\Doctrine\Entity\OAuthAuthorizationCode;
use App\Infrastructure\Doctrine\Entity\OAuthClient;
use App\Infrastructure\Doctrine\Entity\OAuthGrant;
use App\Infrastructure\Doctrine\Entity\User;
use App\Module\OAuth\Repository\OAuthAuthorizationCodeRepositoryInterface;
use App\Shared\DTO\OAuth\OAuthAuthorizationCodeDTO;
use App\Shared\Enum\OAuthScopeEnum;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/** @extends ServiceEntityRepository<OAuthAuthorizationCode> */
class OAuthAuthorizationCodeRepository extends ServiceEntityRepository implements OAuthAuthorizationCodeRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OAuthAuthorizationCode::class);
    }

    /** @param list<OAuthScopeEnum> $scopes */
    public function save(string $codeHash, string $userId, string $clientId, string $redirectUri, string $codeChallenge, array $scopes, string $resource, \DateTimeImmutable $expiresAt): void
    {
        $em = $this->getEntityManager();
        $client = $em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
        if (!$client instanceof OAuthClient) {
            throw new \RuntimeException('OAuth client not found');
        }
        /** @var User $user */
        $user = $em->getReference(User::class, Uuid::fromString($userId));
        $em->persist(new OAuthAuthorizationCode(
            id: Uuid::uuid4(),
            codeHash: $codeHash,
            redirectUri: $redirectUri,
            codeChallenge: $codeChallenge,
            scopes: array_map(static fn (OAuthScopeEnum $scope): string => $scope->value, $scopes),
            resource: $resource,
            expiresAt: $expiresAt,
            user: $user,
            oauthClient: $client,
        ));
        $em->flush();
    }

    public function findByHashForUpdate(string $codeHash): ?OAuthAuthorizationCodeDTO
    {
        $code = $this->createQueryBuilder('code')
            ->where('code.codeHash = :codeHash')
            ->setParameter('codeHash', $codeHash)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
        if (!$code instanceof OAuthAuthorizationCode) {
            return null;
        }

        return OAuthAuthorizationCodeDTO::fromEntity($code);
    }

    public function markUsed(string $id, string $grantId, \DateTimeImmutable $at): void
    {
        $code = $this->find(Uuid::fromString($id));
        if (!$code instanceof OAuthAuthorizationCode) {
            return;
        }
        $code->usedAt = $at;
        $code->oauthGrant = $this->getEntityManager()->getReference(OAuthGrant::class, Uuid::fromString($grantId));
        $this->getEntityManager()->flush();
    }

    public function deleteUnusedForUserAndClient(string $userId, string $clientId): int
    {
        $client = $this->getEntityManager()->getRepository(OAuthClient::class)->findOneBy(['clientId' => $clientId]);
        if (!$client instanceof OAuthClient) {
            return 0;
        }
        $count = $this->createQueryBuilder('code')->delete()->where('code.user = :userId')->andWhere('code.oauthClient = :client')->andWhere('code.usedAt IS NULL')->setParameter('userId', Uuid::fromString($userId))->setParameter('client', $client)->getQuery()->execute();

        return $count;
    }

    public function deleteExpiredOrUsedBefore(\DateTimeImmutable $cutoff): int
    {
        $count = $this->createQueryBuilder('code')->delete()->where('code.expiresAt < :cutoff')->orWhere('code.usedAt IS NOT NULL AND code.usedAt < :cutoff')->setParameter('cutoff', $cutoff)->getQuery()->execute();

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
