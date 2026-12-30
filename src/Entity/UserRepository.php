<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Entity;

use App\Security\WebAuthn\CredentialType;
use Composer\Pcre\Preg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 *
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Enables the account and marks $email as confirmed, but only if it is still the account's address.
     *
     * @return bool false if the address has changed or was confirmed already
     */
    public function confirmEmail(User $user, string $email, \DateTimeImmutable $verifiedAt): bool
    {
        // Compared as binary because the column's collation ignores case and accents
        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE fos_user SET enabled = 1, emailVerifiedAt = :verifiedAt
            WHERE id = :id AND CAST(email AS BINARY) = CAST(:email AS BINARY) AND (enabled = 0 OR emailVerifiedAt IS NULL)',
            ['id' => $user->getId(), 'email' => $email, 'verifiedAt' => $verifiedAt],
            ['verifiedAt' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * Base query for the admin user directory; rows are User entities.
     * App\QueryFilter\User filters narrow it on the `u` alias.
     */
    public function getUsersQueryBuilder(bool $orderByFrozenAt = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u')
            ->orderBy($orderByFrozenAt ? 'u.frozenAt' : 'u.id', \SortDirection::Descending);

        if ($orderByFrozenAt) {
            $qb->addOrderBy('u.id', \SortDirection::Descending);
        }

        return $qb;
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, list<CredentialType>> the types of each user's active WebAuthn credentials, by user id
     */
    public function getWebAuthnCredentialTypes(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        /** @var list<array{userId: int|string, credentialType: CredentialType|string}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(c.user) AS userId, c.credentialType')
            ->from(WebAuthnCredential::class, 'c')
            ->where('c.user IN (:ids)')
            ->andWhere('c.revokedAt IS NULL')
            ->setParameter('ids', $userIds)
            ->getQuery()->getScalarResult();

        $types = [];
        foreach ($rows as $row) {
            $types[(int) $row['userId']][] = $row['credentialType'] instanceof CredentialType ? $row['credentialType'] : CredentialType::from($row['credentialType']);
        }

        return $types;
    }

    public function refreshIfSessionIsCurrent(User $user): bool
    {
        // Check the session version in the same query that refreshes the managed user
        return $this->createQueryBuilder('u')
            ->where('u.id = :id AND u.sessionBuster = :sessionBuster')
            ->setParameter('id', $user->getId())
            ->setParameter('sessionBuster', $user->getSessionBuster())
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult() === $user;
    }

    public function findOneByUsernameOrEmail(string $usernameOrEmail): ?User
    {
        if (Preg::isMatch('/^.+\@\S+\.\S+$/', $usernameOrEmail)) {
            $user = $this->findOneBy(['emailCanonical' => $usernameOrEmail]);
            if (null !== $user) {
                return $user;
            }
        }

        return $this->findOneBy(['usernameCanonical' => $usernameOrEmail]);
    }

    public function usernameExists(string $username): bool
    {
        return (bool) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.usernameCanonical = :username')
            ->setParameter('username', mb_strtolower($username))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param string[]                                  $usernames
     * @param ?array<string, 'ASC'|'asc'|'DESC'|'desc'> $orderBy
     *
     * @return array<string, User>
     */
    public function findEnabledUsersByUsername(array $usernames, ?array $orderBy = null): array
    {
        $matches = $this->findBy([
            'usernameCanonical' => $usernames,
            'enabled' => true,
            'frozen' => null,
        ], $orderBy);

        $users = [];
        foreach ($matches as $match) {
            $users[$match->getUsernameCanonical()] = $match;
        }

        return $users;
    }

    /**
     * @return list<User>
     */
    public function findUsersMissingApiToken(): array
    {
        $qb = $this->createQueryBuilder('u')
            ->where('u.apiToken IS NULL');

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<User>
     */
    public function findUsersMissingSafeApiToken(): array
    {
        $qb = $this->createQueryBuilder('u')
            ->where('u.safeApiToken IS NULL')
            ->setMaxResults(500);

        return $qb->getQuery()->getResult();
    }

    public function getPackageMaintainersQueryBuilder(Package $package, ?User $excludeUser = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('u')
            ->select('u')
            ->innerJoin('u.packages', 'p', 'WITH', 'p.id = :packageId')
            ->setParameter(':packageId', $package->getId())
            ->orderBy('u.usernameCanonical', \SortDirection::Ascending);

        if ($excludeUser) {
            $qb->andWhere('u.id <> :userId')
                ->setParameter(':userId', $excludeUser->getId());
        }

        return $qb;
    }
}
