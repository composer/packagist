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
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Decides whether an account must have Advanced Account Protection turned on.
 * Rules look at the account only, never at the action being performed.
 */
#[AutoconfigureTag]
interface ProtectionRule
{
    public function requiresProtection(User $user): bool;

    /**
     * Why the rule applies, shown to the user, e.g. "Your account has an administrative role."
     */
    public function describe(): string;
}
