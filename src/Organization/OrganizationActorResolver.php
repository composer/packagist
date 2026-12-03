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

namespace App\Organization;

use App\Entity\User;
use App\Organization\Domain\Organization;
use App\Organization\EventStore\Actor;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Decides which actor label an organization event gets. All organization managers use it.
 *  - A self-action, for example a member who leaves, is a member action. See resolveSelfAction().
 *  - An owner acts as a member.
 *  - A Packagist moderator who is not an owner acts as `packagist-admin`.
 *  - Any other user acts as a member.
 *
 * The owners are the members of the owners team. The user who created the organization is not
 * an owner for that reason alone.
 */
final readonly class OrganizationActorResolver
{
    public function __construct(
        private Security $security,
    ) {
    }

    public function resolve(Organization $aggregate, User $actor): Actor
    {
        return $this->resolveFor($aggregate->isOwner($actor->getId()), $actor);
    }

    /**
     * Use this when the caller has not loaded the Organization aggregate and already knows whether
     * $actor is an owner, for example from the organization_team_member table. Otherwise use resolve().
     */
    public function resolveFor(bool $isOwner, User $actor): Actor
    {
        // OrganizationVoter gives moderation rights to ROLE_ADMIN_ORGS, so the same role marks an
        // action as a packagist-admin action.
        if (!$isOwner && $this->security->isGranted('ROLE_ADMIN_ORGS')) {
            return Actor::packagistAdmin($actor);
        }

        return Actor::member($actor);
    }

    /**
     * Use this for an action that a user does to their own membership, for example leave(). A
     * member can always do this without moderation rights, so the event is never a `packagist-admin`
     * event, also when $actor has ROLE_ADMIN_ORGS.
     */
    public function resolveSelfAction(User $actor): Actor
    {
        return Actor::member($actor);
    }
}
