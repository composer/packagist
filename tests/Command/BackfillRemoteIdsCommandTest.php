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

use App\Command\BackfillRemoteIdsCommand;
use App\Entity\AuditRecord;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Log\AuditLogEventType;
use App\Package\RemoteRepositoryLookup;
use App\Service\FallbackGitHubAuthProvider;
use App\Service\Scheduler;
use App\Tests\IntegrationTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class BackfillRemoteIdsCommandTest extends IntegrationTestCase
{
    private MockClock $clock;
    /** @var array<string, list<MockResponse>> */
    private array $responses = [];
    /** @var list<string> */
    private array $requestedUrls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new MockClock('2026-12-13 12:00:00 UTC');
    }

    public function testFillsInMissingIdsAndMarksDeletedRepositories(): void
    {
        $new = $this->storePackage('test/new', 'https://github.com/test/new');
        $known = $this->storePackage('test/known', 'https://gitlab.com/test/known', 'gitlab.com/2');
        $gone = $this->storePackage('test/gone', 'https://github.com/test/gone', 'github.com/3');
        $goneUnknown = $this->storePackage('test/gone-unknown', 'https://bitbucket.org/test/gone-unknown');
        $moved = $this->storePackage('test/moved', 'https://github.com/test/moved', 'github.com/4');
        $selfHosted = $this->storePackage('test/self-hosted', 'https://git.example.org/test/self-hosted.git');
        $failing = $this->storePackage('test/failing', 'https://codeberg.org/test/failing');
        $complete = $this->storePackage('test/complete', 'https://github.com/test/complete', 'github.com/6', '60');
        $mismatchFrozen = $this->storePackage('test/frozen', 'https://github.com/test/frozen', 'github.com/7', freeze: PackageFreezeReason::RemoteIdMismatch);
        $goneFrozen = $this->storePackage('test/gone-frozen', 'https://github.com/test/gone-frozen', 'github.com/8', freeze: PackageFreezeReason::Gone);
        $recreated = $this->storePackage('test/recreated', 'https://github.com/test/recreated', freeze: PackageFreezeReason::Gone);
        $cameBack = $this->storePackage('test/came-back', 'https://github.com/test/came-back', 'github.com/11', freeze: PackageFreezeReason::Gone);

        $this->respond('https://api.github.com/repos/test/new', ['id' => 1, 'owner' => ['id' => 10]]);
        $this->respond('https://gitlab.com/api/v4/projects/test%2Fknown', ['id' => 2, 'namespace' => ['id' => 20]]);
        $this->respond('https://api.github.com/repos/test/gone', 404);
        $this->respond('https://api.bitbucket.org/2.0/repositories/test/gone-unknown?fields=uuid,workspace.uuid,links.html.href', 404);
        $this->respond('https://api.github.com/repos/test/moved', ['id' => 5, 'owner' => ['id' => 50]]);
        $this->respond('https://codeberg.org/api/v1/repos/test/failing', 500);
        $this->respond('https://api.github.com/repos/test/gone-frozen', 404);
        $this->respond('https://api.github.com/repos/test/recreated', ['id' => 10, 'owner' => ['id' => 100]]);
        $this->respond('https://api.github.com/repos/test/came-back', ['id' => 11, 'owner' => ['id' => 110]]);

        $tester = $this->runBackfill([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['github.com/1', '10'], $this->getIds($new));
        self::assertSame(['gitlab.com/2', '20'], $this->getIds($known));
        self::assertSame(['github.com/3', Package::REMOTE_OWNER_GONE], $this->getIds($gone));
        self::assertSame([null, Package::REMOTE_OWNER_GONE], $this->getIds($goneUnknown));
        self::assertSame(['github.com/4', null], $this->getIds($moved), 'A mismatch is left for the updater to resolve');
        self::assertSame([null, null], $this->getIds($selfHosted));
        self::assertSame([null, null], $this->getIds($failing));
        self::assertSame(['github.com/6', '60'], $this->getIds($complete));
        self::assertSame(['github.com/7', null], $this->getIds($mismatchFrozen));
        self::assertSame(['github.com/8', Package::REMOTE_OWNER_GONE], $this->getIds($goneFrozen));
        self::assertSame([null, Package::REMOTE_OWNER_GONE], $this->getIds($recreated), 'A repository found at the URL of a package frozen as gone was re-created');
        self::assertSame(['github.com/11', '110'], $this->getIds($cameBack), 'The known repository coming back is fine');

        $output = $tester->getDisplay();
        self::assertStringContainsString('Remote id mismatch, left for the next update to resolve: test/moved: known github.com/4, found github.com/5', $output);
        self::assertSame(PackageFreezeReason::Gone, $this->reload($gone)->getFreezeReason());
        self::assertSame(PackageFreezeReason::Gone, $this->reload($goneUnknown)->getFreezeReason());
        self::assertSame(PackageFreezeReason::RemoteIdMismatch, $this->reload($mismatchFrozen)->getFreezeReason());
        self::assertFalse($this->reload($new)->isFrozen());
        self::assertFalse($this->reload($failing)->isFrozen());
        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::PackageFrozen, 'packageId' => $gone->getId()]);
        self::assertNotNull($audit);
        self::assertSame('The repository host reported it missing while backfilling remote ids', $audit->attributes['internalReason']);

        foreach (['stored: 1', 'owner added: 2', 'gone: 4', 'mismatch: 1', 'unsupported: 1', 'failed: 1', 'frozen as gone: 2', 'url updated: 0'] as $count) {
            self::assertStringContainsString($count, $output);
        }
        self::assertStringContainsString('Done, the last package id was '.$cameBack->getId(), $output);

        // only the failures and what remains unknown are looked up again
        $this->requestedUrls = [];
        $this->respond('https://api.github.com/repos/test/moved', ['id' => 5, 'owner' => ['id' => 50]]);
        $this->respond('https://codeberg.org/api/v1/repos/test/failing', ['id' => 9, 'owner' => ['id' => 90]]);
        $this->runBackfill([]);

        self::assertSame(['https://api.github.com/repos/test/moved', 'https://codeberg.org/api/v1/repos/test/failing'], $this->requestedUrls);
        self::assertSame(['codeberg.org/9', '90'], $this->getIds($failing));
    }

    public function testDryRunStoresNothing(): void
    {
        $new = $this->storePackage('test/new', 'https://github.com/test/new');
        $gone = $this->storePackage('test/gone', 'https://github.com/test/gone', 'github.com/3');
        $this->respond('https://api.github.com/repos/test/new', ['id' => 1, 'owner' => ['id' => 10]]);
        $this->respond('https://api.github.com/repos/test/gone', 404);

        $tester = $this->runBackfill(['--dry-run' => true]);

        self::assertSame([null, null], $this->getIds($new));
        self::assertSame(['github.com/3', null], $this->getIds($gone));
        self::assertStringContainsString('[dry-run] stored: 1', $tester->getDisplay());
        self::assertStringContainsString('[dry-run] gone: 1', $tester->getDisplay());
        self::assertStringContainsString('[dry-run] frozen as gone: 1', $tester->getDisplay());
        self::assertFalse($this->reload($gone)->isFrozen());
    }

    public function testFollowsRenamedRepositories(): void
    {
        $renamed = $this->storePackage('test/renamed', 'https://github.com/test/old-name');
        $frozen = $this->storePackage('test/frozen', 'https://github.com/test/frozen-old', 'github.com/2', '20', PackageFreezeReason::Spam);
        $mismatch = $this->storePackage('test/mismatch', 'https://github.com/test/mismatch-old', 'github.com/3');
        // a transfer keeps the repository id on GitHub
        $transferred = $this->storePackage('test/transferred', 'https://github.com/old-owner/transferred', 'github.com/5', '50');
        $this->respond('https://api.github.com/repos/test/old-name', ['id' => 1, 'owner' => ['id' => 10], 'html_url' => 'https://github.com/test/new-name']);
        $this->respond('https://api.github.com/repos/test/frozen-old', ['id' => 2, 'owner' => ['id' => 20], 'html_url' => 'https://github.com/test/frozen-new']);
        $this->respond('https://api.github.com/repos/test/mismatch-old', ['id' => 4, 'owner' => ['id' => 40], 'html_url' => 'https://github.com/test/mismatch-new']);
        $this->respond('https://api.github.com/repos/old-owner/transferred', ['id' => 5, 'owner' => ['id' => 51], 'html_url' => 'https://github.com/new-owner/transferred']);

        $scheduler = $this->createMock(Scheduler::class);
        $scheduler->expects($this->exactly(2))->method('scheduleUpdate')->with($this->callback(static fn (Package $package) => \in_array($package->getId(), [$renamed->getId(), $transferred->getId()], true)), 'backfill remote ids', true, false, null, true);
        $tester = $this->runBackfill(['--all' => true], $scheduler);

        self::assertSame('https://github.com/test/new-name', $this->reload($renamed)->getRepository());
        self::assertSame(['github.com/1', '10'], $this->getIds($renamed), 'Moving keeps the remote id');
        self::assertSame('https://github.com/test/frozen-new', $this->reload($frozen)->getRepository(), 'Frozen packages follow too, without an update');
        self::assertSame('https://github.com/test/mismatch-old', $this->reload($mismatch)->getRepository(), 'Another repository is not followed');
        self::assertSame('https://github.com/new-owner/transferred', $this->reload($transferred)->getRepository());
        self::assertSame(['github.com/5', '51'], $this->getIds($transferred), 'A transfer updates the owner along with the URL');
        self::assertStringContainsString('url updated: 3', $tester->getDisplay());

        $audit = $this->getEM()->getRepository(AuditRecord::class)->findOneBy(['type' => AuditLogEventType::CanonicalUrlChanged, 'packageId' => $renamed->getId()]);
        self::assertNotNull($audit);
    }

    public function testAllAlsoRefreshesPackagesWithKnownIds(): void
    {
        $transferred = $this->storePackage('test/transferred', 'https://github.com/test/transferred', 'github.com/1', '10');
        $current = $this->storePackage('test/current', 'https://github.com/test/current', 'github.com/2', '20');
        $markedGone = $this->storePackage('test/marked-gone', 'https://github.com/test/marked-gone', 'github.com/3', Package::REMOTE_OWNER_GONE);
        $this->respond('https://api.github.com/repos/test/transferred', ['id' => 1, 'owner' => ['id' => 11]]);
        $this->respond('https://api.github.com/repos/test/current', ['id' => 2, 'owner' => ['id' => 20]]);

        $this->runBackfill([]);
        self::assertSame([], $this->requestedUrls, 'Without --all only missing ids are looked up');

        $tester = $this->runBackfill(['--all' => true]);

        self::assertSame(['github.com/1', '11'], $this->getIds($transferred));
        self::assertSame(['github.com/2', '20'], $this->getIds($current));
        self::assertSame(['github.com/3', Package::REMOTE_OWNER_GONE], $this->getIds($markedGone));
        self::assertNotContains('https://api.github.com/repos/test/marked-gone', $this->requestedUrls);
        self::assertStringContainsString('owner updated: 1', $tester->getDisplay());
        self::assertStringContainsString('up to date: 1', $tester->getDisplay());
    }

    public function testResumesFromTheGivenId(): void
    {
        $skipped = $this->storePackage('test/skipped', 'https://github.com/test/skipped');
        $resumed = $this->storePackage('test/resumed', 'https://github.com/test/resumed');
        $this->respond('https://api.github.com/repos/test/resumed', ['id' => 1, 'owner' => ['id' => 10]]);

        $this->runBackfill(['--from-id' => (string) $resumed->getId()]);

        self::assertSame(['https://api.github.com/repos/test/resumed'], $this->requestedUrls);
        self::assertSame([null, null], $this->getIds($skipped));
        self::assertSame(['github.com/1', '10'], $this->getIds($resumed));
    }

    public function testWaitsOutShortRateLimits(): void
    {
        $package = $this->storePackage('test/pkg', 'https://github.com/test/pkg');
        $this->respond('https://api.github.com/repos/test/pkg', new MockResponse('', ['http_code' => 429, 'response_headers' => ['retry-after' => '60']]));
        $this->respond('https://api.github.com/repos/test/pkg', ['id' => 1, 'owner' => ['id' => 10]]);

        $tester = $this->runBackfill([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['github.com/1', '10'], $this->getIds($package));
        self::assertSame('2026-12-13 12:01:01', $this->clock->now()->format('Y-m-d H:i:s'));
        self::assertStringContainsString('Rate limited by github.com, waiting 61s', $tester->getDisplay());
    }

    #[TestWith([['retry-after' => '7200']])]
    #[TestWith([[]])]
    public function testStopsWithTheIdToResumeFromOnLongOrUnknownRateLimits(array $headers): void
    {
        $done = $this->storePackage('test/done', 'https://github.com/test/done');
        $limited = $this->storePackage('test/limited', 'https://github.com/test/limited');
        $this->respond('https://api.github.com/repos/test/done', ['id' => 1, 'owner' => ['id' => 10]]);
        $this->respond('https://api.github.com/repos/test/limited', new MockResponse('', ['http_code' => 429, 'response_headers' => $headers]));

        $tester = $this->runBackfill([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['github.com/1', '10'], $this->getIds($done));
        self::assertSame([null, null], $this->getIds($limited));
        self::assertStringContainsString('resume with --from-id='.$limited->getId(), $tester->getDisplay());
        self::assertSame('2026-12-13 12:00:00', $this->clock->now()->format('Y-m-d H:i:s'));
    }

    public function testRejectsAnInvalidFromId(): void
    {
        self::assertSame(Command::INVALID, $this->runBackfill(['--from-id' => 'abc'])->getStatusCode());
    }

    private function storePackage(string $name, string $url, ?string $remoteId = null, ?string $ownerId = null, ?PackageFreezeReason $freeze = null): Package
    {
        $package = self::createPackage($name, $url, $remoteId);
        $package->setRemoteId($remoteId, $ownerId);
        if (null !== $freeze) {
            $package->freeze($freeze);
        }
        $this->store($package);

        return $package;
    }

    /**
     * @param array<string, mixed>|int|MockResponse $response a repository, or an HTTP status
     */
    private function respond(string $url, array|int|MockResponse $response): void
    {
        $this->responses[$url][] = match (true) {
            $response instanceof MockResponse => $response,
            \is_int($response) => new MockResponse('', ['http_code' => $response]),
            default => new MockResponse(json_encode($response, \JSON_THROW_ON_ERROR)),
        };
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function runBackfill(array $options, ?Scheduler $scheduler = null): CommandTester
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;
            if ([] === ($this->responses[$url] ?? [])) {
                throw new \LogicException('Unexpected request to '.$url);
            }

            return array_shift($this->responses[$url]);
        });
        $lookup = new RemoteRepositoryLookup($httpClient, $this->createStub(FallbackGitHubAuthProvider::class), $this->clock);

        $tester = new CommandTester(new BackfillRemoteIdsCommand(
            self::getContainer()->get(Connection::class),
            self::getContainer()->get(ManagerRegistry::class),
            $lookup,
            $scheduler ?? $this->createStub(Scheduler::class),
            $this->clock,
        ));
        $tester->execute($options, ['capture_stderr_separately' => false]);

        return $tester;
    }

    private function reload(Package $package): Package
    {
        $reloaded = $this->getEM()->getRepository(Package::class)->find($package->getId());
        self::assertNotNull($reloaded);
        $this->getEM()->refresh($reloaded);

        return $reloaded;
    }

    /**
     * @return array{string|null, string|null}
     */
    private function getIds(Package $package): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT remoteId, remoteOwnerId FROM package WHERE id = :id', ['id' => $package->getId()]);
        self::assertIsArray($row);

        return [$row['remoteId'], $row['remoteOwnerId']];
    }
}
