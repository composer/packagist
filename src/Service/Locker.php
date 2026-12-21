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

namespace App\Service;

use App\Util\DoctrineTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class Locker
{
    use DoctrineTrait;

    public function __construct(
        private ManagerRegistry $doctrine,
        // MySQL locks are server-wide, so parallel test workers on their own databases would share them
        #[Autowire('%env(default::TEST_TOKEN)%')]
        private ?string $testToken = null,
    ) {
    }

    public function lockName(string $id): string
    {
        return $this->testToken !== null && $this->testToken !== '' ? 'test'.$this->testToken.'_'.$id : $id;
    }

    public function lockPackageUpdate(int $packageId, int $timeout = 0): bool
    {
        $this->ensurePrimaryConnection();

        return (bool) $this->getConn()->fetchOne('SELECT GET_LOCK(:id, :timeout)', ['id' => $this->lockName('package_update_'.$packageId), 'timeout' => $timeout]);
    }

    public function unlockPackageUpdate(int $packageId): void
    {
        $this->ensurePrimaryConnection();

        $this->getConn()->fetchOne('SELECT RELEASE_LOCK(:id)', ['id' => $this->lockName('package_update_'.$packageId)]);
    }

    public function lockSecurityAdvisory(string $processId, int $timeout = 0): bool
    {
        $this->ensurePrimaryConnection();

        return (bool) $this->getConn()->fetchOne('SELECT GET_LOCK(:id, :timeout)', ['id' => $this->lockName('security_advisory_'.$processId), 'timeout' => $timeout]);
    }

    public function unlockSecurityAdvisory(string $processId): void
    {
        $this->ensurePrimaryConnection();

        $this->getConn()->fetchOne('SELECT RELEASE_LOCK(:id)', ['id' => $this->lockName('security_advisory_'.$processId)]);
    }

    public function lockFilterList(string $processId, int $timeout = 0): bool
    {
        $this->ensurePrimaryConnection();

        return (bool) $this->getConn()->fetchOne('SELECT GET_LOCK(:id, :timeout)', ['id' => $this->lockName('filter_list_'.$processId), 'timeout' => $timeout]);
    }

    public function unlockFilterList(string $processId): void
    {
        $this->ensurePrimaryConnection();

        $this->getConn()->fetchOne('SELECT RELEASE_LOCK(:id)', ['id' => $this->lockName('filter_list_'.$processId)]);
    }

    public function lockCommand(string $command, int $timeout = 0): bool
    {
        $this->ensurePrimaryConnection();

        return (bool) $this->getConn()->fetchOne(
            'SELECT GET_LOCK(:id, :timeout)',
            ['id' => $this->lockName($command), 'timeout' => $timeout]
        );
    }

    public function unlockCommand(string $command): void
    {
        $this->ensurePrimaryConnection();

        $this->getConn()->fetchOne(
            'SELECT RELEASE_LOCK(:id)',
            ['id' => $this->lockName($command)]
        );
    }

    public function lockAccountSecurity(int $userId, int $timeout = 0): bool
    {
        return $this->lockCommand('account_security_'.$userId, $timeout);
    }

    public function unlockAccountSecurity(int $userId): void
    {
        $this->unlockCommand('account_security_'.$userId);
    }

    private function ensurePrimaryConnection(): void
    {
        $connection = $this->getConn();
        if ($connection instanceof PrimaryReadReplicaConnection) {
            $connection->ensureConnectedToPrimary();
        }
    }

    private function getConn(): Connection
    {
        return $this->getEM()->getConnection();
    }
}
