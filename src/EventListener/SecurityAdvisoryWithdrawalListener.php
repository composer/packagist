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

use App\Entity\SecurityAdvisory;
use App\Entity\SecurityAdvisoryWithdrawal;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\Event\LifecycleEventArgs;

#[AsEntityListener(event: 'preRemove', entity: SecurityAdvisory::class)]
class SecurityAdvisoryWithdrawalListener
{
    /**
     * @param LifecycleEventArgs<EntityManager> $event
     */
    public function preRemove(SecurityAdvisory $advisory, LifecycleEventArgs $event): void
    {
        // automatic blocks are only applied at creation, so such an advisory was never public; admin blocks hide a published one
        if ($advisory->isAutomaticallyBlocked()) {
            return;
        }

        $event->getObjectManager()->persist(SecurityAdvisoryWithdrawal::fromAdvisory($advisory));
    }
}
