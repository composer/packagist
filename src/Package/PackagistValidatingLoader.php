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

namespace App\Package;

use Composer\Package\BasePackage;
use Composer\Package\Loader\LoaderInterface;
use Composer\Util\Filesystem;

/**
 * Packagist-specific validation on top of Composer's ValidatingArrayLoader
 */
class PackagistValidatingLoader implements LoaderInterface
{
    public function __construct(private readonly LoaderInterface $loader)
    {
    }

    public function load(array $config, string $class = 'Composer\Package\CompletePackage'): BasePackage
    {
        // a local dist or source would make Composer install files from the user's own filesystem
        if (is_array($config['dist'] ?? null) && is_string($config['dist']['type'] ?? null) && strtolower(trim($config['dist']['type'])) === 'path') {
            throw new \UnexpectedValueException('dist.type "path" is not allowed');
        }

        if (is_array($config['source'] ?? null) && is_string($config['source']['type'] ?? null) && \in_array(strtolower(trim($config['source']['type'])), ['perforce', 'fossil'], true)) {
            throw new \UnexpectedValueException('source.type "'.$config['source']['type'].'" is not allowed');
        }

        foreach (['dist', 'source'] as $key) {
            $url = is_array($config[$key] ?? null) ? ($config[$key]['url'] ?? null) : null;
            if (is_string($url) && (0 === stripos(trim($url), 'file:') || Filesystem::isLocalPath(trim($url)))) {
                throw new \UnexpectedValueException($key.'.url must not be a local path');
            }
        }

        return $this->loader->load($config, $class);
    }
}
