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

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MaintainerInvitation>
 */
class MaintainerInvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MaintainerInvitation::class);
    }

    /**
     * Returns the invitation for this package and user, expired or not.
     */
    public function findOneByPackageAndUser(Package $package, User $user): ?MaintainerInvitation
    {
        return $this->findOneBy(['package' => $package, 'user' => $user]);
    }

    /**
     * Returns the invitations of the package that the invited users can still accept, oldest first.
     *
     * @return list<MaintainerInvitation>
     */
    public function findActiveByPackage(Package $package): array
    {
        /** @var list<MaintainerInvitation> $invitations */
        $invitations = $this->createQueryBuilder('i')
            ->addSelect('u', 'ib')
            ->join('i.user', 'u')
            ->leftJoin('i.invitedBy', 'ib')
            ->where('i.package = :package')
            ->andWhere('i.expiresAt >= :now')
            ->orderBy('i.createdAt', 'ASC')
            ->setParameter('package', $package)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();

        return self::filterAcceptable($invitations);
    }

    /**
     * Returns the invitations that the user can still accept, oldest first. Also loads the
     * maintainers of each package, because the profile page shows who a transfer removes.
     *
     * @return list<MaintainerInvitation>
     */
    public function findActiveByUser(User $user): array
    {
        /** @var list<MaintainerInvitation> $invitations */
        $invitations = $this->createQueryBuilder('i')
            ->addSelect('p', 'm', 'ib')
            ->join('i.package', 'p')
            ->leftJoin('p.maintainers', 'm')
            ->leftJoin('i.invitedBy', 'ib')
            ->where('i.user = :user')
            ->andWhere('i.expiresAt >= :now')
            ->orderBy('i.createdAt', 'ASC')
            ->setParameter('user', $user)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();

        return self::filterAcceptable($invitations);
    }

    /**
     * Leaves out invitations from users whose account was deleted or frozen.
     *
     * @param list<MaintainerInvitation> $invitations
     *
     * @return list<MaintainerInvitation>
     */
    private static function filterAcceptable(array $invitations): array
    {
        return array_values(array_filter($invitations, static fn (MaintainerInvitation $invitation) => $invitation->hasValidInviter()));
    }

    /**
     * Returns all invitations of the package, also those that can no longer be accepted.
     *
     * @return list<MaintainerInvitation>
     */
    public function findByPackage(Package $package): array
    {
        return $this->findBy(['package' => $package]);
    }
}
