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

namespace App\Tests\Command;

use App\Command\TransferOwnershipCommand;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\User;
use App\Model\PackageManager;
use App\Tests\IntegrationTestCase;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TransferOwnershipCommandTest extends IntegrationTestCase
{
    private CommandTester $commandTester;

    private Package $package1;
    private Package $package2;
    private Package $package3;

    protected function setUp(): void
    {
        parent::setUp();

        $alice = self::createUser('alice', 'alice@example.org');
        $bob = self::createUser('bob', 'bob@example.org');
        $john = self::createUser('john', 'john@example.org');
        $this->store($alice, $bob, $john);

        $this->package1 = self::createPackage('vendor1/package1', 'https://github.com/vendor1/package1', maintainers: [$john, $alice]);
        $this->package2 = self::createPackage('vendor1/package2', 'https://github.com/vendor1/package2', maintainers: [$john, $bob]);
        $this->package3 = self::createPackage('vendor2/package1', 'https://github.com/vendor2/package1', maintainers: [$john]);
        $this->store($this->package1, $this->package2, $this->package3);

        $command = new TransferOwnershipCommand(self::getContainer()->get(ManagerRegistry::class), self::getContainer()->get(PackageManager::class));
        $this->commandTester = new CommandTester($command);
    }

    public function testExecuteSuccessForVendor(): void
    {
        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor1',
            'maintainers' => ['bob', 'alice'],
        ]);

        $this->commandTester->assertCommandIsSuccessful();

        $em = self::getEM();
        $em->clear();

        $package1 = $em->find(Package::class, $this->package1->getId());
        $package2 = $em->find(Package::class, $this->package2->getId());
        $package3 = $em->find(Package::class, $this->package3->getId());

        $this->assertNotNull($package1);
        $this->assertNotNull($package2);
        $this->assertNotNull($package3);

        // At least one current maintainer stays on each package: alice on package1, bob on
        // package2. So john, who is not in the new list, is removed at once. The other new
        // maintainer only gets an invitation and is added when they accept.
        $callable = static fn (User $user) => $user->getUsernameCanonical();
        $this->assertEqualsCanonicalizing(['alice'], array_map($callable, $package1->getMaintainers()->toArray()));
        $this->assertEqualsCanonicalizing(['bob'], array_map($callable, $package2->getMaintainers()->toArray()));
        $this->assertEqualsCanonicalizing(['john'], array_map($callable, $package3->getMaintainers()->toArray()), 'vendor2 packages should not be changed');
        $this->assertSame(['bob'], $this->getInvitedUsernames($package1));
        $this->assertSame(['alice'], $this->getInvitedUsernames($package2));
        $this->assertSame([], $this->getInvitedUsernames($package3));
        $this->assertEmailCount(2);
    }

    public function testExecuteToNewUsersSendsOneEmailAndRemovesOnAcceptance(): void
    {
        $carol = self::createUser('carol', 'carol@example.org');
        $this->store($carol);

        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor1',
            'maintainers' => ['carol'],
        ]);

        $this->commandTester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Invited carol to 2 packages', $this->commandTester->getDisplay());

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage(0);
        $this->assertNotNull($email);
        $this->assertEmailHeaderSame($email, 'To', 'carol@example.org');
        $this->assertEmailHeaderSame($email, 'Subject', 'You have been invited to maintain 2 packages');

        $em = self::getEM();
        $em->clear();
        $package1 = $em->find(Package::class, $this->package1->getId());
        $this->assertNotNull($package1);
        $callable = static fn (User $user) => $user->getUsernameCanonical();
        $this->assertEqualsCanonicalizing(['john', 'alice'], array_map($callable, $package1->getMaintainers()->toArray()), 'maintainers stay until carol accepts');

        $invitation = $em->getRepository(MaintainerInvitation::class)->findOneBy(['package' => $package1->getId()]);
        $this->assertNotNull($invitation);
        self::getContainer()->get(PackageManager::class)->acceptMaintainerInvitation($invitation);
        $em->flush();
        $this->assertSame(['carol'], array_values(array_map($callable, $package1->getMaintainers()->toArray())));
        $this->assertEmailCount(1, message: 'the removed maintainers get no email, as before invitations');
    }

    public function testExecuteWithRemoveNowRemovesTheCurrentMaintainers(): void
    {
        $carol = self::createUser('carol', 'carol@example.org');
        $this->store($carol);

        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor2/package1',
            'maintainers' => ['carol'],
            '--remove-current-maintainers-now' => true,
        ]);

        $this->commandTester->assertCommandIsSuccessful();

        $em = self::getEM();
        $em->clear();
        $package3 = $em->find(Package::class, $this->package3->getId());
        $this->assertNotNull($package3);
        $this->assertTrue($package3->getMaintainers()->isEmpty());
        $this->assertSame(['carol'], $this->getInvitedUsernames($package3));
    }

    /**
     * @return list<string>
     */
    private function getInvitedUsernames(Package $package): array
    {
        return array_map(
            static fn (MaintainerInvitation $invitation) => $invitation->user->getUsernameCanonical(),
            self::getEM()->getRepository(MaintainerInvitation::class)->findBy(['package' => $package->getId()]),
        );
    }

    public function testExecuteSuccessForPackage(): void
    {
        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor2/package1',
            'maintainers' => ['john', 'alice'],
        ]);

        $this->commandTester->assertCommandIsSuccessful();

        $em = self::getEM();
        $em->clear();

        $package2 = $em->find(Package::class, $this->package2->getId());
        $package3 = $em->find(Package::class, $this->package3->getId());

        $this->assertNotNull($package2);
        $this->assertNotNull($package3);

        $callable = static fn (User $user): string => $user->getUsernameCanonical();
        $this->assertEqualsCanonicalizing(['bob', 'john'], array_map($callable, $package2->getMaintainers()->toArray()), 'vendor1 packages should not be changed');
        $this->assertEqualsCanonicalizing(['john'], array_map($callable, $package3->getMaintainers()->toArray()));
        $this->assertSame(['alice'], $this->getInvitedUsernames($package3));
    }

    public function testExecuteWithDryRunDoesNothing(): void
    {
        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor1',
            'maintainers' => ['alice'],
            '--dry-run' => true,
        ]);

        $this->commandTester->assertCommandIsSuccessful();

        $em = self::getEM();
        $em->clear();

        $package1 = $em->find(Package::class, $this->package1->getId());
        $package2 = $em->find(Package::class, $this->package2->getId());

        $this->assertNotNull($package1);
        $this->assertNotNull($package2);

        $callable = static fn (User $user): string => $user->getUsernameCanonical();
        $this->assertEqualsCanonicalizing(['john', 'alice'], array_map($callable, $package1->getMaintainers()->toArray()));
    }

    public function testExecuteFailsWithUnknownMaintainers(): void
    {
        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor1',
            'maintainers' => ['unknown1', 'alice', 'unknown2'],
        ]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('2 maintainers could not be found', $output);
    }

    public function testExecuteFailsWithDisabledMaintainers(): void
    {
        $tom = self::createUser('tom', 'tom@example.org', enabled: false);
        $this->store($tom);

        $this->commandTester->execute([
            'vendorOrPackage' => 'vendor1',
            'maintainers' => ['alice', 'tom'],
        ]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('1 maintainers could not be found', $output);
    }

    public function testExecuteFailsIfNoVendorPackagesFound(): void
    {
        $this->commandTester->execute([
            'vendorOrPackage' => 'foobar',
            'maintainers' => ['bob', 'alice'],
        ]);

        $this->assertSame(Command::FAILURE, $this->commandTester->getStatusCode());

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('No packages found for foobar', $output);
    }
}
