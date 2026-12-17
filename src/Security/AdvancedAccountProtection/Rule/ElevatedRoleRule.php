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

namespace App\Security\AdvancedAccountProtection\Rule;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

class ElevatedRoleRule implements ProtectionRule
{
    public function __construct(
        private RoleHierarchyInterface $roles,
        #[Autowire('%env(bool:default::APP_DEV_SKIP_ADMIN_AAP)%')] private bool $skipInDev = false,
        #[Autowire('%kernel.environment%')] private string $environment = 'prod',
    ) {
    }

    public function requiresProtection(User $user): bool
    {
        // Lets admin features be tried locally without hardware keys; never honoured outside dev
        if ($this->skipInDev && $this->environment === 'dev') {
            return false;
        }

        $roles = $this->roles->getReachableRoleNames($user->getRoles());

        // While in beta, only accounts that can see Advanced Account Protection are required to use it
        if (!\in_array('ROLE_BETA_AAP', $roles, true)) {
            return false;
        }

        // Beta roles only preview features and grant no privileges
        return array_any($roles, static fn (string $role): bool => $role !== 'ROLE_USER' && !str_starts_with($role, 'ROLE_BETA_'));
    }

    public function describe(): string
    {
        return 'Your account has an administrative or moderation role.';
    }
}
