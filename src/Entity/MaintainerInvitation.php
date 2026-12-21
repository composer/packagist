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

use Doctrine\ORM\Mapping as ORM;

/**
 * Invitation for a user to become a maintainer of a package. The row is deleted when the invitation is
 * accepted, declined or cancelled. The history is kept in the audit log.
 */
#[ORM\Entity(repositoryClass: MaintainerInvitationRepository::class)]
#[ORM\Table(name: 'maintainer_invitation')]
#[ORM\UniqueConstraint(name: 'maintainer_invitation_package_user_uniq', columns: ['package_id', 'user_id'])]
#[ORM\Index(name: 'maintainer_invitation_user_idx', columns: ['user_id', 'expiresAt'])]
class MaintainerInvitation
{
    public const int VALIDITY_DAYS = 30;

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    public private(set) ?int $id = null;

    #[ORM\Column]
    public private(set) \DateTimeImmutable $createdAt;

    #[ORM\Column]
    public private(set) \DateTimeImmutable $expiresAt;

    /**
     * The IDs of the maintainers that a pending transfer removes when the invited user accepts.
     * It is set only on a transfer that removes all current maintainers. The removal waits, so
     * that the package always keeps at least one maintainer.
     *
     * @var list<int>
     */
    #[ORM\Column(type: 'json')]
    public private(set) array $maintainerIdsToRemove = [];

    /**
     * True if the packagist:transfer-ownership command sent the invitation. Such an invitation
     * is valid without an $invitedBy user.
     */
    #[ORM\Column]
    public private(set) bool $invitedByPackagistAdmin;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Package::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly Package $package,

        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public readonly User $user,

        /** Null once the inviting user is deleted. */
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'invited_by_id', nullable: true, onDelete: 'SET NULL')]
        public private(set) ?User $invitedBy,
        bool $invitedByPackagistAdmin = false,
    ) {
        self::assertInviter($invitedBy, $invitedByPackagistAdmin);
        $this->invitedByPackagistAdmin = $invitedByPackagistAdmin;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+'.self::VALIDITY_DAYS.' days');
    }

    /**
     * Invites the user again. Reuses the row, because each user can have only one per package.
     */
    public function renew(?User $invitedBy, bool $invitedByPackagistAdmin = false): void
    {
        self::assertInviter($invitedBy, $invitedByPackagistAdmin);
        $this->invitedBy = $invitedBy;
        $this->invitedByPackagistAdmin = $invitedByPackagistAdmin;
        $this->createdAt = new \DateTimeImmutable();
        $this->expiresAt = $this->createdAt->modify('+'.self::VALIDITY_DAYS.' days');
        $this->maintainerIdsToRemove = [];
    }

    /**
     * @param list<User> $maintainers
     */
    public function setMaintainersToRemove(array $maintainers): void
    {
        $this->maintainerIdsToRemove = array_values(array_map(static fn (User $user) => (int) $user->getId(), $maintainers));
    }

    public function completesTransfer(): bool
    {
        return $this->maintainerIdsToRemove !== [];
    }

    /**
     * A deleted or frozen user must not be able to add maintainers through an old invitation.
     */
    public function hasValidInviter(): bool
    {
        if ($this->invitedByPackagistAdmin) {
            return true;
        }

        return $this->invitedBy !== null && $this->invitedBy->isAccountActive();
    }

    public function isAcceptable(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return !$this->isExpired($now) && $this->hasValidInviter();
    }

    public function isExpired(\DateTimeImmutable $now = new \DateTimeImmutable()): bool
    {
        return $now > $this->expiresAt;
    }

    /**
     * An invitation without an inviting user is valid only when the packagist:transfer-ownership
     * command sends it. The command must say so with $invitedByPackagistAdmin.
     */
    private static function assertInviter(?User $invitedBy, bool $invitedByPackagistAdmin): void
    {
        if (($invitedBy === null) !== $invitedByPackagistAdmin) {
            throw new \LogicException('An invitation needs either an inviting user or $invitedByPackagistAdmin');
        }
    }
}
