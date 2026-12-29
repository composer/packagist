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

namespace App\Model;

use App\Entity\Download;
use App\Entity\Package;
use App\Entity\Version;
use App\Util\DoctrineTrait;
use Composer\Pcre\Preg;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Predis\Client;
use Predis\PredisException;

/**
 * Manages the download counts for packages.
 */
class DownloadManager
{
    use DoctrineTrait;

    public function __construct(private Client $redis, private ManagerRegistry $doctrine)
    {
    }

    /**
     * Gets the total, monthly, and daily download counts for an entire package or optionally a version.
     *
     * @return array{total: int, monthly: int, daily: float}
     */
    public function getDownloads(Package|int $package, Version|int|null $version = null): array
    {
        if ($package instanceof Package) {
            $package = $package->getId();
        }

        if ($version instanceof Version) {
            $version = $version->getId();
        }

        $type = Download::TYPE_PACKAGE;
        $id = $package;
        $keyBase = 'dl:'.$package;

        if ($version !== null) {
            $id = $version;
            $type = Download::TYPE_VERSION;
            $keyBase .= '-'.$version;
        }

        $record = $this->getEM()->getRepository(Download::class)->findOneBy(['id' => $id, 'type' => $type]);
        $dlData = $record ? $record->getData() : [];

        $keyBase .= ':';
        $date = new \DateTime();
        $todayDate = (int) $date->format('Ymd');
        $yesterdayDate = date('Ymd', ((int) $date->format('U')) - 86400);

        // fetch today, yesterday and the latest total from redis
        $redisData = $this->redis->mget([$keyBase.$todayDate, $keyBase.$yesterdayDate, 'dl:'.$package]);
        $monthly = 0;
        for ($i = 0; $i < 30; $i++) {
            // current day and previous day might not be in db yet or incomplete, so we take the data from redis if there is still data there
            if ($i <= 1) {
                $monthly += $redisData[$i] ?? $dlData[(int) $date->format('Ymd')] ?? 0;
            } else {
                $monthly += $dlData[(int) $date->format('Ymd')] ?? 0;
            }
            $date->modify('-1 day');
        }

        $total = (int) $redisData[2];
        if ($version) {
            $total = $record ? $record->getTotal() : 0;
        }

        // how much of yesterday to add to today to make it a whole day (sort of..)
        $dayRatio = (2400 - (int) date('Hi')) / 2400;

        $result = [
            'total' => $total,
            'monthly' => $monthly,
            'daily' => round(($redisData[0] ?? $dlData[$todayDate] ?? 0) + (($redisData[1] ?? $dlData[$yesterdayDate] ?? 0) * $dayRatio)),
        ];

        return $result;
    }

    /**
     * Counts a page view of the package and returns the running total.
     *
     * Only the "too many views with no downloads" spam heuristic reads this, so callers should
     * skip it once that heuristic can no longer fire for the package - it is a Redis write on an
     * otherwise read-only request.
     */
    public function incrementViews(Package|int $package): int
    {
        if ($package instanceof Package) {
            $package = $package->getId();
        }

        return $this->redis->incr('views:'.$package);
    }

    /**
     * Drops the view counters of the given packages.
     *
     * Safe to call as soon as the spam heuristic can no longer fire for a package: nothing else
     * reads the counter, so from that point on the key is only taking up space in Redis. Losing a
     * counter costs nothing either, hence the swallowed Redis failure - callers are mid-way through
     * more important work (verifying a vendor, deleting a package) and must not fail over this.
     */
    public function deleteViews(int ...$packageIds): void
    {
        if (\count($packageIds) === 0) {
            return;
        }

        try {
            $this->redis->del(array_map(static fn (int $id): string => 'views:'.$id, $packageIds));
        } catch (PredisException) {
        }
    }

    /**
     * Gets the total download count for a package.
     */
    public function getTotalDownloads(Package|int $package): int
    {
        if ($package instanceof Package) {
            $package = $package->getId();
        }

        return (int) $this->redis->get('dl:'.$package) ?: 0;
    }

    /**
     * Gets total download counts for multiple package IDs.
     *
     * @param array<int> $packageIds
     *
     * @return array<int, int> a map of package ID to download count
     */
    public function getPackagesDownloads(array $packageIds): array
    {
        $keys = [];

        foreach ($packageIds as $id) {
            if (ctype_digit((string) $id)) {
                $keys[$id] = 'dl:'.$id;
            }
        }

        if (!$keys) {
            return [];
        }

        $res = array_map('intval', $this->redis->mget(array_values($keys)));

        return array_combine(array_keys($keys), $res);
    }

    /**
     * Tracks downloads by updating the relevant keys.
     *
     * @param list<array{id: int, vid: int, minor: string}> $jobs Each job contains id (package id), vid (version id) and ip keys
     */
    public function addDownloads(array $jobs, string $ip, string $phpMinor, string $phpMinorPlatform): void
    {
        if (!$jobs) {
            return;
        }

        $now = time();
        $throttleBoundary = strtotime('tomorrow 12:00:00', $now - 86400 / 2);
        // Spread the expiry over an hour past the boundary. Every key in a window used to share one
        // absolute PEXPIREAT, so the whole day's throttle keys were freed in a single millisecond and
        // stalled Redis' main thread. The key name rotates at the boundary, so lingering is harmless.
        $throttleExpiry = ($throttleBoundary + random_int(0, 3600)) * 1000;
        // NB the label must come from the un-jittered boundary, or it would vary between requests
        // inside one window and split the throttle counters across keys.
        $throttleDay = date('Ymd', $throttleBoundary);
        $day = date('Ymd', $now);
        $month = date('Ym', $now);

        // init keys, see numInitKeys in lua script
        $args = [
            'downloads',
            'downloads:'.$day,
            'downloads:'.$month,
            'php:'.$phpMinor.':',
            'phpplatform:'.$phpMinorPlatform.':',
            // one throttle key per IP per window, holding packageId => request count
            'throttle:'.$ip.':'.$throttleDay,
        ];

        $packageIds = [];
        foreach ($jobs as $job) {
            $package = $job['id'];
            $version = $job['vid'];
            $minorVersion = str_replace(':', '', $job['minor']);
            $packageIds[] = $package;

            // job keys, see numKeysPerJob in lua script
            $args[] = 'dl:'.$package;
            $args[] = 'dl:'.$package.':'.$day;
            $args[] = 'dl:'.$package.'-'.$version.':'.$day;
            $args[] = 'phpplatform:'.$package.'-'.$minorVersion.':'.$phpMinorPlatform.':'.$day;
        }

        // actual args, see SCALAR_ARGS in DownloadsIncr, then one package id per job
        $args[] = $day;
        $args[] = $month;
        $args[] = $throttleExpiry;
        foreach ($packageIds as $packageId) {
            $args[] = $packageId;
        }

        /* @phpstan-ignore-next-line method.notFound */
        $this->redis->downloadsIncr(...$args);
    }

    /**
     * @param string[] $keys
     */
    public function transferDownloadsToDb(int $packageId, array $keys, \DateTimeImmutable $now): void
    {
        $package = $this->getEM()->getRepository(Package::class)->find($packageId);
        // package was deleted in the meantime, abort
        if (!$package) {
            $this->redis->unlink($keys);

            return;
        }

        $versionsWithDownloads = [];
        foreach ($keys as $key) {
            if (Preg::isMatch('{^dl:'.$packageId.'-(\d+):\d+$}', $key, $match)) {
                $versionsWithDownloads[(int) $match[1]] = true;
            }
        }

        $versionIds = $this->getEM()->getConnection()->fetchFirstColumn(
            'SELECT id FROM package_version WHERE id IN (:ids)',
            ['ids' => array_keys($versionsWithDownloads)],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $versionIds = array_map('intval', $versionIds);
        unset($versionsWithDownloads);

        sort($keys);

        $values = $this->redis->mget($keys);

        $buffer = [];
        $lastPrefix = null;

        foreach ($keys as $index => $key) {
            $prefix = Preg::replace('{:\d+$}', ':', $key);

            if ($lastPrefix && $prefix !== $lastPrefix && $buffer) {
                $this->createDbRecordsForKeys($package, $buffer, $versionIds, $now);
                $buffer = [];
            }

            $buffer[$key] = (int) $values[$index];
            $lastPrefix = $prefix;
        }

        if ($buffer) {
            $this->createDbRecordsForKeys($package, $buffer, $versionIds, $now);
        }

        $this->getEM()->flush();

        $this->redis->unlink($keys);
    }

    /**
     * @param array<string, int> $keys            array of keys => dl count
     * @param list<int>          $validVersionIds
     */
    private function createDbRecordsForKeys(Package $package, array $keys, array $validVersionIds, \DateTimeImmutable $now): void
    {
        reset($keys);
        [$id, $type] = $this->getKeyInfo((string) key($keys));

        // skip if the version was deleted in the meantime
        if ($type === Download::TYPE_VERSION && !\in_array($id, $validVersionIds, true)) {
            return;
        }

        $record = $this->getEM()->getRepository(Download::class)->findOneBy(['id' => $id, 'type' => $type]);
        $isNewRecord = false;
        if (!$record) {
            $record = new Download();
            $record->setId($id);
            $record->setType($type);
            $record->setPackage($package);
            $isNewRecord = true;
        }

        $record->setLastUpdated($now);

        foreach ($keys as $key => $val) {
            if (!Preg::isMatch('{:(\d+)$}', $key, $match)) {
                throw new \LogicException('Malformed key does not end with a date stamp in form YYYYMMDD');
            }
            $date = $match[1];
            if ($val > 0) {
                $record->setDataPoint($date, $val);
            }
        }

        // only store records for packages or for versions that have had downloads to avoid storing empty records
        if (!$isNewRecord || $type === Download::TYPE_PACKAGE || \count($record->getData()) > 0) {
            $this->getEM()->persist($record);
        }

        $record->computeSum();
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function getKeyInfo(string $key): array
    {
        if (Preg::isMatch('{^dl:(\d+):}', $key, $match)) {
            return [(int) $match[1], Download::TYPE_PACKAGE];
        }

        if (Preg::isMatch('{^dl:\d+-(\d+):}', $key, $match)) {
            return [(int) $match[1], Download::TYPE_VERSION];
        }

        throw new \LogicException('Invalid key given: '.$key);
    }
}
