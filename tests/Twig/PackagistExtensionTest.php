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

namespace App\Tests\Twig;

use App\Security\Voter\OrganizationActions;
use App\Security\Voter\PackageActions;
use App\Twig\PackagistExtension;
use PHPUnit\Framework\TestCase;

class PackagistExtensionTest extends TestCase
{
    public function testActionFunctionsResolveUnprefixedNames(): void
    {
        $extension = $this->extension();

        self::assertSame(PackageActions::Edit->value, $extension->packageAction('edit'));
        self::assertSame(PackageActions::AdminDeleteVersion->value, $extension->packageAction('admin_delete_version'));
        self::assertSame(OrganizationActions::Edit->value, $extension->organizationAction('edit'));
        self::assertSame(OrganizationActions::RemoveTeamMember->value, $extension->organizationAction('remove_team_member'));
    }

    public function testUnknownPackageActionThrows(): void
    {
        $this->expectException(\ValueError::class);
        $this->extension()->packageAction('remove_team_member');
    }

    public function testUnknownOrganizationActionThrows(): void
    {
        $this->expectException(\ValueError::class);
        $this->extension()->organizationAction('organization_edit');
    }

    private function extension(): PackagistExtension
    {
        return new \ReflectionClass(PackagistExtension::class)->newInstanceWithoutConstructor();
    }
}
