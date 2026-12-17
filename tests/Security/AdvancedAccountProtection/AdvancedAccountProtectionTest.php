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

namespace App\Tests\Security\AdvancedAccountProtection;

use App\Entity\Package;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\Voter\PackageActions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

class AdvancedAccountProtectionTest extends TestCase
{
    #[TestWith([PackageActions::Edit])]
    #[TestWith(['package_edit'])]
    public function testIsGrantedOrConfirmableChecksTheActionValue(PackageActions|string $attribute): void
    {
        $package = new Package();
        $security = $this->createMock(Security::class);
        $security->expects(self::once())->method('isGranted')->with('package_edit', $package)->willReturn(true);

        self::assertTrue($this->advancedAccountProtection($security)->isGrantedOrConfirmable($attribute, $package));
    }

    private function advancedAccountProtection(Security $security): AdvancedAccountProtection
    {
        $reflection = new \ReflectionClass(AdvancedAccountProtection::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('security')->setValue($instance, $security);

        return $instance;
    }
}
