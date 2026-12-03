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

use App\Entity\Organization as OrganizationReadModel;
use App\Entity\User;
use App\Entity\UserRepository;
use App\Organization\Domain\Exception\TeamNameTakenException;
use App\Organization\Domain\Exception\TeamNotFoundException;
use App\Organization\Domain\Exception\TeamProtectedException;
use App\Organization\Domain\Organization;
use App\Organization\Domain\TeamName;
use App\Organization\EventStore\EventStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\Uid\Ulid;

/**
 * Application service for team & member management. Follows the reconstitute → command → append
 * pattern of {@see OrganizationManager}: external facts (2FA, admin status) are resolved here, the
 * aggregate enforces the domain invariants, and the projection's unique constraint is the final
 * backstop for team-name uniqueness.
 */
final class OrganizationMembershipManager
{
    public function __construct(
        private readonly EventStore $eventStore,
        private readonly UserRepository $userRepo,
        private readonly OrganizationActorResolver $actorResolver,
    ) {
    }

    /**
     * @throws TeamNameTakenException
     */
    public function createTeam(OrganizationReadModel $organization, User $actor, string $name, ?string $ip): void
    {
        $teamName = new TeamName($name);

        $this->mutate($organization, $actor, static fn (Organization $org) => $org->createTeam(new Ulid(), $teamName), $ip);
    }

    /**
     * @throws TeamNotFoundException
     * @throws TeamProtectedException
     * @throws TeamNameTakenException
     */
    public function renameTeam(OrganizationReadModel $organization, User $actor, Ulid $teamId, string $name, ?string $ip): void
    {
        $teamName = new TeamName($name);

        $this->mutate($organization, $actor, static fn (Organization $org) => $org->renameTeam($teamId, $teamName), $ip);
    }

    public function deleteTeam(OrganizationReadModel $organization, User $actor, Ulid $teamId, ?string $ip): void
    {
        $this->mutate($organization, $actor, static fn (Organization $org) => $org->deleteTeam($teamId), $ip);
    }

    public function addTeamMember(OrganizationReadModel $organization, User $actor, Ulid $teamId, int $userId, ?string $ip): void
    {
        $targetHasTwoFactor = $this->userRepo->find($userId)?->hasSecondFactorAuthenticationEnabled() ?? false;

        $this->mutate($organization, $actor, static fn (Organization $org) => $org->addTeamMember($teamId, $userId, $targetHasTwoFactor), $ip);
    }

    public function removeTeamMember(OrganizationReadModel $organization, User $actor, Ulid $teamId, int $userId, ?string $ip): void
    {
        $this->mutate($organization, $actor, static fn (Organization $org) => $org->removeTeamMember($teamId, $userId), $ip);
    }

    public function removeMember(OrganizationReadModel $organization, User $actor, int $userId, ?string $ip): void
    {
        $this->mutate($organization, $actor, static fn (Organization $org) => $org->removeMember($userId), $ip);
    }

    /**
     * The acting user leaves the org entirely (all teams).
     */
    public function leave(OrganizationReadModel $organization, User $actor, ?string $ip): void
    {
        $this->mutate($organization, $actor, static fn (Organization $org) => $org->leave($actor->getId()), $ip, isSelfAction: true);
    }

    /**
     * @param callable(Organization): void $command
     * @param bool                         $isSelfAction true when $actor changes only their own membership, see {@see OrganizationActorResolver::resolveSelfAction()}
     */
    private function mutate(OrganizationReadModel $organization, User $actor, callable $command, ?string $ip, bool $isSelfAction = false): void
    {
        $aggregate = Organization::reconstitute(
            $organization->id,
            $this->eventStore->loadHistory($organization->id),
        );

        // The actor label must show who $actor was when they did the action, not who they are after it.
        // So decide the label before $command runs, because $command can change whether $actor is an owner.
        // Example: an owner with ROLE_ADMIN_ORGS removes themselves from the owners team. After the change
        // they are not an owner, so they would get the packagist-admin label, but they acted as an owner.
        $resolvedActor = $isSelfAction
            ? $this->actorResolver->resolveSelfAction($actor)
            : $this->actorResolver->resolve($aggregate, $actor);

        $command($aggregate);

        try {
            $this->eventStore->append($aggregate, $resolvedActor, $ip);
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'org_team_name_uniq')) {
                throw new TeamNameTakenException('A team with this name already exists in this organization.', 0, $e);
            }

            throw $e;
        }
    }
}
