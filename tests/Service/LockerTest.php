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


namespace App\Tests\Service;

use App\Service\Locker;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class LockerTest extends TestCase
{
    #[TestWith([null])]
    #[TestWith([''])]
    public function testLockNamesAreUnchangedOutsideParallelTests(?string $token): void
    {
        self::assertSame('package_update_42', new Locker($this->createStub(ManagerRegistry::class), $token)->lockName('package_update_42'));
    }

    public function testParallelTestWorkersGetTheirOwnLockNames(): void
    {
        self::assertSame('test3_package_update_42', new Locker($this->createStub(ManagerRegistry::class), '3')->lockName('package_update_42'));
    }
}
