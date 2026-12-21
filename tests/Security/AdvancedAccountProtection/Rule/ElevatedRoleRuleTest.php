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

namespace App\Tests\Security\AdvancedAccountProtection\Rule;

use App\Entity\User;
use App\Security\AdvancedAccountProtection\Rule\ElevatedRoleRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

class ElevatedRoleRuleTest extends TestCase
{
    /**
     * @param list<string> $roles
     */
    #[DataProvider('provideCases')]
    public function testRequiresProtection(array $roles, bool $skip, string $environment, bool $expected): void
    {
        $rule = new ElevatedRoleRule(new RoleHierarchy(['ROLE_ADMIN' => ['ROLE_DELETE_PACKAGES']]), $skip, $environment);
        $user = new User();
        $user->setRoles($roles);

        self::assertSame($expected, $rule->requiresProtection($user));
    }

    /**
     * @return iterable<string, array{list<string>, bool, string, bool}>
     */
    public static function provideCases(): iterable
    {
        yield 'admin' => [['ROLE_BETA_AAP', 'ROLE_ADMIN'], false, 'prod', true];
        yield 'plain beta user' => [['ROLE_BETA_AAP'], false, 'prod', false];
        yield 'admin outside the beta' => [['ROLE_ADMIN'], false, 'prod', false];
        yield 'admin with skip in dev' => [['ROLE_BETA_AAP', 'ROLE_ADMIN'], true, 'dev', false];
        yield 'admin with skip in prod' => [['ROLE_BETA_AAP', 'ROLE_ADMIN'], true, 'prod', true];
        yield 'admin with skip in test' => [['ROLE_BETA_AAP', 'ROLE_ADMIN'], true, 'test', true];
        yield 'admin in dev without skip' => [['ROLE_BETA_AAP', 'ROLE_ADMIN'], false, 'dev', true];
    }
}
