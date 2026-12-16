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

namespace App\EventListener;

use App\Entity\AuditRecord;
use App\Entity\Package;
use App\Entity\User;
use App\Event\PackageAbandonedEvent;
use App\Event\PackageUnabandonedEvent;
use App\Log\ActorLabel;
use App\Util\DoctrineTrait;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEntityListener(event: 'postPersist', entity: Package::class)]
#[AsEntityListener(event: 'preRemove', entity: Package::class)]
#[AsEntityListener(event: 'preUpdate', entity: Package::class)]
#[AsEntityListener(event: 'postUpdate', entity: Package::class)]
class PackageListener
{
    use DoctrineTrait;

    /** @var list<AuditRecord> */
    private array $buffered = [];

    public function __construct(
        private ManagerRegistry $doctrine,
        private Security $security,
    ) {
    }

    /**
     * @param LifecycleEventArgs<EntityManager> $event
     */
    public function postPersist(Package $package, LifecycleEventArgs $event): void
    {
        $actor = $this->getUser();
        $this->getEM()->getRepository(AuditRecord::class)->insert(AuditRecord::packageCreated($package, $actor, $this->getResultingMaintainer($package, $actor)));
    }

    /**
     * The owner the package ends up with, when that is someone other than whoever created it: a
     * moderator submitting on behalf of a user, or any non-web path where there is no acting user.
     */
    private function getResultingMaintainer(Package $package, ?User $actor): ?User
    {
        $maintainers = $package->getMaintainers();
        if ($maintainers->count() !== 1) {
            return null;
        }

        $maintainer = $maintainers->first();
        if ($maintainer === false || $maintainer->getId() === $actor?->getId()) {
            return null;
        }

        return $maintainer;
    }

    #[AsEventListener]
    public function onPackageAbandoned(PackageAbandonedEvent $event): void
    {
        $package = $event->getPackage();
        $this->buffered[] = AuditRecord::packageAbandoned($package, $this->getUser(), $package->getReplacementPackage(), $event->getReason());
    }

    #[AsEventListener]
    public function onPackageUnabandoned(PackageUnabandonedEvent $event): void
    {
        $package = $event->getPackage();
        $this->buffered[] = AuditRecord::packageUnabandoned($package, $this->getUser());
    }

    /**
     * @param LifecycleEventArgs<EntityManager> $event
     */
    public function preRemove(Package $package, LifecycleEventArgs $event): void
    {
        $record = AuditRecord::packageDeleted($package, $this->getUser(), $package->getAuditDeletionReason(), $package->getAuditDeletionInternalReason());
        $this->getEM()->persist($record);
        // let the record be flushed together with the entity
    }

    public function preUpdate(Package $package, PreUpdateEventArgs $event): void
    {
        if ($event->hasChangedField('repository')) {
            // buffering things to be inserted in postUpdate once we can confirm it is done
            // the owner changes in the same flush as the URL, after a transfer or an edit
            $oldRemoteOwnerId = $event->hasChangedField('remoteOwnerId') ? $event->getOldValue('remoteOwnerId') : $package->remoteOwnerId;
            $this->buffered[] = AuditRecord::canonicalUrlChange($package, $this->getUser(), $event->getOldValue('repository'), $oldRemoteOwnerId);
        }

        // replacing a known id is recorded by the Updater as a RemoteIdChanged
        $remoteIdFilled = $event->hasChangedField('remoteId') && null === $event->getOldValue('remoteId') && null !== $package->getRemoteId();
        $ownerFilled = !$event->hasChangedField('remoteId') && $event->hasChangedField('remoteOwnerId') && null === $event->getOldValue('remoteOwnerId') && null !== $package->remoteOwnerId;
        if ($remoteIdFilled || $ownerFilled) {
            $this->buffered[] = AuditRecord::remoteIdsRecorded($package);
        }

        if ($event->hasChangedField('frozen')) {
            $oldFrozen = $event->getOldValue('frozen');
            $newFrozen = $package->getFreezeReason();

            if ($newFrozen !== null) {
                // Package was frozen (frozen reason is now set)
                $this->buffered[] = AuditRecord::packageFrozen($package, $this->getUser(), $newFrozen, $package->auditActorFallback ?? ActorLabel::Automation, $package->auditFreezeInternalReason);
            } elseif ($oldFrozen !== null) {
                // Package was unfrozen (frozen reason is now null)
                $this->buffered[] = AuditRecord::packageUnfrozen($package, $this->getUser(), $package->auditActorFallback ?? ActorLabel::Automation);
            }
        }
    }

    /**
     * @param LifecycleEventArgs<EntityManager> $event
     */
    public function postUpdate(Package $package, LifecycleEventArgs $event): void
    {
        if ($this->buffered) {
            $repo = $this->getEM()->getRepository(AuditRecord::class);
            foreach ($this->buffered as $record) {
                $repo->insert($record);
            }
            $this->buffered = [];
        }
    }

    private function getUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}
