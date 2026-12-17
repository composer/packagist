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

namespace App\Tests\SecurityAdvisory;

use App\SecurityAdvisory\AdvisoryIndex;
use PHPUnit\Framework\TestCase;

class AdvisoryIndexTest extends TestCase
{
    public function testBoundsAreConservativeAndIndependentOfRowOrder(): void
    {
        $rows = [
            ['packageName' => 'acme/a', 'affectedVersions' => '>=1,<2 || >=3,<4.0.0'],
            ['packageName' => 'acme/b', 'affectedVersions' => '<2.0.0'],
            ['packageName' => 'acme/b', 'affectedVersions' => '<=2.0.0'],
            ['packageName' => 'acme/c', 'affectedVersions' => '>=1'],
            ['packageName' => 'acme/c', 'affectedVersions' => '<2'],
            ['packageName' => 'acme/d', 'affectedVersions' => 'dev-main'],
            ['packageName' => 'acme/e', 'affectedVersions' => 'invalid'],
            ['packageName' => 'acme/f', 'affectedVersions' => '<V2.0.0'],
            ['packageName' => 'acme/g', 'affectedVersions' => '<2.0.0-beta1'],
        ];
        $index = AdvisoryIndex::build($rows, 1800000000);
        self::assertNotNull($index);
        self::assertSame($index, AdvisoryIndex::build(array_reverse($rows), 1800000001));
        $data = json_decode($index['json'], true);
        self::assertSame([
            'acme/a' => '<4.0.0.0',
            'acme/b' => '<=2.0.0.0',
            'acme/c' => '*',
            'acme/d' => '*',
            'acme/e' => '*',
            'acme/f' => '*',
            'acme/g' => '<2.0.0.0-beta1',
        ], $data['bounds']);
        self::assertSame(hash('sha256', json_encode($data['bounds'], \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)), $index['sha256']);

        $renewed = AdvisoryIndex::build($rows, 1800000300);
        self::assertSame($index['sha256'], $renewed['sha256']);
        self::assertSame(1800000300, json_decode($renewed['json'], true)['generated-at']);
    }

    public function testNeverPublishesAnEmptyOrTruncatedIndex(): void
    {
        self::assertNull(AdvisoryIndex::build([], 0));
        $rows = [];
        for ($i = 0; $i < 4097; ++$i) {
            $rows[] = ['packageName' => 'acme/p'.$i, 'affectedVersions' => '*'];
        }
        self::assertNull(AdvisoryIndex::build($rows, 0));
        $rows = [];
        for ($i = 0; $i < 1024; ++$i) {
            $rows[] = ['packageName' => 'acme/'.str_repeat('a', 150).$i, 'affectedVersions' => '*'];
        }
        self::assertNull(AdvisoryIndex::build($rows, 0));
    }
}
