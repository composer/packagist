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

namespace App\Security\AdvancedAccountProtection;

/**
 * Marks an action enum case that Advanced Account Protection does not treat as a sensitive action,
 * so it needs no recent confirmation. Every other action is sensitive.
 */
#[\Attribute(\Attribute::TARGET_CLASS_CONSTANT)]
final class NotSensitive
{
    /**
     * @param bool $unlessMustEnable still refused while a rule requires the account to turn the mode on
     */
    public function __construct(public readonly bool $unlessMustEnable = false)
    {
    }
}
