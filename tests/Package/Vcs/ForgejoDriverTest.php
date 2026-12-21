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

namespace App\Tests\Package\Vcs;

use App\Package\Vcs\ForgejoDriver;
use App\Package\VcsRepositoryFactory;
use Composer\IO\NullIO;
use Composer\Util\Http\Response;
use Composer\Util\HttpDownloader;
use Composer\Util\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ForgejoDriverTest extends TestCase
{
    /**
     * @return iterable<string, array{list<array{name: string, type: string}>, string|null}>
     */
    public static function provideRootEntries(): iterable
    {
        yield 'lowercase markdown' => [[['name' => 'LICENSE', 'type' => 'file'], ['name' => 'readme.md', 'type' => 'file']], 'readme.md'];
        yield 'mixed case markdown' => [[['name' => 'ReadMe.MD', 'type' => 'file']], 'ReadMe.MD'];
        yield 'markdown wins over text' => [[['name' => 'README', 'type' => 'file'], ['name' => 'readme.txt', 'type' => 'file'], ['name' => 'Readme.md', 'type' => 'file']], 'Readme.md'];
        yield 'text wins over no extension' => [[['name' => 'README', 'type' => 'file'], ['name' => 'README.txt', 'type' => 'file']], 'README.txt'];
        yield 'no extension' => [[['name' => 'readme', 'type' => 'file']], 'readme'];
        yield 'directories are skipped' => [[['name' => 'readme.md', 'type' => 'dir']], null];
        yield 'unsupported formats are skipped' => [[['name' => 'README.rst', 'type' => 'file'], ['name' => 'readme.md.bak', 'type' => 'file']], null];
        yield 'no readme' => [[['name' => 'composer.json', 'type' => 'file']], null];
    }

    /**
     * @param list<array{name: string, type: string}> $entries
     */
    #[DataProvider('provideRootEntries')]
    public function testFindsTheReadmeWhateverItsCase(array $entries, ?string $expected): void
    {
        $driver = $this->createDriver([
            'https://codeberg.org/api/v1/repos/acme/pkg/contents?ref=main' => $entries,
        ]);

        self::assertSame($expected, $driver->findReadmeFile('main'));
    }

    /**
     * @param array<string, mixed> $responses
     */
    private function createDriver(array $responses): ForgejoDriver
    {
        $responses['https://codeberg.org/api/v1/repos/acme/pkg'] = [
            'id' => 1,
            'owner' => ['id' => 10, 'login' => 'acme'],
            'html_url' => 'https://codeberg.org/acme/pkg',
            'clone_url' => 'https://codeberg.org/acme/pkg.git',
            'ssh_url' => 'git@codeberg.org:acme/pkg.git',
            'private' => false,
            'default_branch' => 'main',
            'has_issues' => true,
            'archived' => false,
        ];

        $httpDownloader = $this->createStub(HttpDownloader::class);
        $httpDownloader->method('get')->willReturnCallback(static function (string $url) use ($responses): Response {
            if (!isset($responses[$url])) {
                throw new \LogicException('Unexpected request to '.$url);
            }

            return new Response(['url' => $url], 200, [], json_encode($responses[$url], \JSON_THROW_ON_ERROR));
        });

        $driver = new ForgejoDriver(['url' => 'https://codeberg.org/acme/pkg'], new NullIO(), VcsRepositoryFactory::createConfig(), $httpDownloader, $this->createStub(ProcessExecutor::class));
        $driver->initialize();

        return $driver;
    }
}
