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

namespace App\Security\Voter;

use App\Support\SupportRequestType;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<value-of<AdminActions>, mixed> */
class AdminVoter extends Voter
{
    public function __construct(private AccessDecisionManagerInterface $accessDecisionManager)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return AdminActions::tryFrom($attribute) !== null;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $roles = match (AdminActions::from($attribute)) {
            AdminActions::FreezeUser => ['ROLE_DISABLE_USERS'],
            AdminActions::ChangeUserEmail, AdminActions::ManageBetaAccess => ['ROLE_ADMIN'],
            AdminActions::FreezePackage, AdminActions::MarkPackageNotSpam => ['ROLE_DISABLE_PACKAGES'],
            AdminActions::ManageFilterLists => ['ROLE_ADMIN_FILTER_LISTS'],
            AdminActions::ManageSecurityAdvisories => ['ROLE_ADMIN_SECURITY_ADVISORIES'],
            AdminActions::CreateOrganization => ['ROLE_ADMIN_ORGS'],
            // Each request type has its own role, checked against the request itself in the controller
            AdminActions::HandleSupportRequests, AdminActions::WriteSupportMessages => array_map(static fn (SupportRequestType $type): string => $type->requiredRole(), SupportRequestType::cases()),
        };

        return array_any($roles, fn (string $role): bool => $this->accessDecisionManager->decide($token, [$role]));
    }
}
