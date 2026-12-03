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

use App\Command\MigrateGitHubHooksCommand;
use App\Entity\Job;
use App\Service\Scheduler;
use App\Tests\IntegrationTestCase;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Console\Tester\CommandTester;

class MigrateGitHubHooksCommandTest extends IntegrationTestCase
{
    public function testSchedulesAHookUpdateForUsersWithATokenAndAGitHubPackage(): void
    {
        $withHooks = self::createUser('hooks', 'hooks@example.org', apiToken: 'token-1', safeApiToken: 'safe-1', githubId: '1');
        $withHooks->setGithubToken('gho_hooks');
        $second = self::createUser('second', 'second@example.org', apiToken: 'token-2', safeApiToken: 'safe-2', githubId: '2');
        $second->setGithubToken('gho_second');
        $noToken = self::createUser('notoken', 'notoken@example.org', apiToken: 'token-3', safeApiToken: 'safe-3', githubId: '3');
        $gitlabOnly = self::createUser('gitlab', 'gitlab@example.org', apiToken: 'token-4', safeApiToken: 'safe-4', githubId: '4');
        $gitlabOnly->setGithubToken('gho_gitlab');
        $this->store(
            $withHooks,
            $second,
            $noToken,
            $gitlabOnly,
            self::createPackage('acme/one', 'https://github.com/acme/one', maintainers: [$withHooks, $noToken]),
            self::createPackage('acme/two', 'https://github.com/acme/two', maintainers: [$withHooks, $second]),
            self::createPackage('acme/three', 'https://gitlab.com/acme/three', maintainers: [$gitlabOnly]),
        );

        $tester = new CommandTester(new MigrateGitHubHooksCommand(
            self::getContainer()->get(ManagerRegistry::class),
            self::getContainer()->get(Scheduler::class),
        ));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        $jobs = self::getEM()->getRepository(Job::class)->findBy(['type' => 'githubuser:migrate']);
        $userIds = array_map(static fn (Job $job) => $job->getPayload()['id'], $jobs);
        sort($userIds);
        self::assertSame([$withHooks->getId(), $second->getId()], $userIds);
    }
}
