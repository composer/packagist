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

namespace App\Tests\Package;

use App\Package\RemoteRepositoryIdentity;
use App\Package\Vcs\ForgejoDriver;
use App\Package\Vcs\GitBitbucketDriver;
use App\Package\VcsRepositoryFactory;
use Composer\IO\NullIO;
use Composer\Repository\Vcs\GitHubDriver;
use Composer\Repository\Vcs\GitLabDriver;
use Composer\Repository\Vcs\VcsDriverInterface;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use Composer\Util\ProcessExecutor;
use PHPUnit\Framework\TestCase;

class RemoteRepositoryIdentityTest extends TestCase
{
    public function testGitHub(): void
    {
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRepoData')->willReturn(['id' => 1, 'owner' => ['id' => 10]]);

        self::assertEquals(new RemoteRepositoryIdentity('github.com/1', '10'), RemoteRepositoryIdentity::fromDriver($driver));
    }

    public function testGitLabUsesTheNamespaceAsOwner(): void
    {
        $driver = $this->createStub(GitLabDriver::class);
        $driver->method('getRepoData')->willReturn(['id' => 1, 'namespace' => ['id' => 10, 'kind' => 'group']]);

        self::assertEquals(new RemoteRepositoryIdentity('gitlab.com/1', '10'), RemoteRepositoryIdentity::fromDriver($driver));
    }

    public function testBitbucketUsesTheWorkspaceAsOwner(): void
    {
        $driver = $this->createDriver(GitBitbucketDriver::class, 'https://bitbucket.org/acme/pkg.git', [
            'https://api.bitbucket.org/2.0/repositories/acme/pkg?fields=-project%2C-owner' => [
                'uuid' => '{aaaa-1111}',
                'workspace' => ['uuid' => '{bbbb-2222}', 'slug' => 'acme'],
                'scm' => 'git',
                'has_issues' => false,
                'website' => null,
                'mainbranch' => ['name' => 'main'],
                'links' => [
                    'clone' => [['name' => 'https', 'href' => 'https://bitbucket.org/acme/pkg.git']],
                    'branches' => ['href' => 'https://api.bitbucket.org/2.0/repositories/acme/pkg/refs/branches'],
                    'tags' => ['href' => 'https://api.bitbucket.org/2.0/repositories/acme/pkg/refs/tags'],
                    'html' => ['href' => 'https://bitbucket.org/acme/pkg'],
                ],
            ],
        ]);

        self::assertEquals(new RemoteRepositoryIdentity('bitbucket.org/aaaa-1111', 'bbbb-2222', 'https://bitbucket.org/acme/pkg'), RemoteRepositoryIdentity::fromDriver($driver));
    }

    public function testForgejo(): void
    {
        $driver = $this->createDriver(ForgejoDriver::class, 'https://codeberg.org/acme/pkg', [
            'https://codeberg.org/api/v1/repos/acme/pkg' => [
                'id' => 1,
                'owner' => ['id' => 10, 'login' => 'acme'],
                // the host comes from the URL queried, whatever the server claims
                'html_url' => 'https://github.com/acme/pkg',
                'clone_url' => 'https://codeberg.org/acme/pkg.git',
                'ssh_url' => 'git@codeberg.org:acme/pkg.git',
                'private' => false,
                'default_branch' => 'main',
                'has_issues' => true,
                'archived' => false,
            ],
        ]);

        self::assertEquals(new RemoteRepositoryIdentity('codeberg.org/1', '10'), RemoteRepositoryIdentity::fromDriver($driver));
    }

    public function testMissingRepositoryIdGivesNoIdentity(): void
    {
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRepoData')->willReturn(['owner' => ['id' => 10]]);

        self::assertNull(RemoteRepositoryIdentity::fromDriver($driver));
    }

    public function testMissingOwnerKeepsTheRepositoryId(): void
    {
        $driver = $this->createStub(GitHubDriver::class);
        $driver->method('getRepoData')->willReturn(['id' => 1]);

        self::assertEquals(new RemoteRepositoryIdentity('github.com/1', null), RemoteRepositoryIdentity::fromDriver($driver));
    }

    /**
     * @template T of VcsDriverInterface
     *
     * @param class-string<T>                     $class
     * @param array<string, array<string, mixed>> $responses
     *
     * @return T
     */
    private function createDriver(string $class, string $url, array $responses): VcsDriverInterface
    {
        $httpDownloader = $this->createStub(HttpDownloader::class);
        $httpDownloader->method('get')->willReturnCallback(static function (string $url) use ($responses): Response {
            if (!isset($responses[$url])) {
                throw new \LogicException('Unexpected request to '.$url);
            }

            return new Response(['url' => $url], 200, [], json_encode($responses[$url], \JSON_THROW_ON_ERROR));
        });

        $driver = new $class(['url' => $url], new NullIO(), VcsRepositoryFactory::createConfig(), $httpDownloader, $this->createStub(ProcessExecutor::class));
        $driver->initialize();

        return $driver;
    }
}
