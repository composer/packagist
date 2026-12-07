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
use Composer\Package\Version\VersionParser;
use Composer\Pcre\Preg;

/**
 * Packagist-specific validation on top of Composer's ValidatingArrayLoader
 */
class PackagistValidatingLoader implements LoaderInterface
{
    private const array DIST_TYPES = ['zip', 'tar', 'xz', 'gzip', 'rar', 'phar', 'file', 'zstd', 'tar-zstd'];

    /** @var array<string, true> lowercased normalized versions */
    private array $rejectedVersions = [];

    public function __construct(private readonly LoaderInterface $loader)
    {
    }

    public function load(array $config, string $class = 'Composer\Package\CompletePackage'): BasePackage
    {
        // a composer.json can hardcode its dist/source, only allow what Packagist's own drivers or a plain download produce
        $error = $this->findDistError($config['dist'] ?? null) ?? $this->findSourceError($config['source'] ?? null);
        if (null !== $error) {
            $this->rejectedVersions[strtolower($this->getNormalizedVersion($config))] = true;

            throw new \UnexpectedValueException($error);
        }

        return $this->loader->load($config, $class);
    }

    public function isRejected(string $normalizedVersion): bool
    {
        return isset($this->rejectedVersions[strtolower($normalizedVersion)]);
    }

    private function findDistError(mixed $dist): ?string
    {
        if (null === $dist) {
            return null;
        }
        if (!\is_array($dist) || !\is_string($dist['type'] ?? null) || !\is_string($dist['url'] ?? null)) {
            return 'dist must have a type and url';
        }
        if (!\in_array(strtolower($dist['type']), self::DIST_TYPES, true)) {
            return 'dist.type must be one of '.implode(', ', self::DIST_TYPES);
        }
        if (!Preg::isMatch('{^https?://}i', $dist['url'])) {
            return 'dist.url must be an http(s) URL';
        }

        return null;
    }

    private function findSourceError(mixed $source): ?string
    {
        // an empty type marks the package as not installable from source (e.g. phpstan/phpstan), the Updater stores no source then
        if (null === $source || (\is_array($source) && '' === ($source['type'] ?? null))) {
            return null;
        }
        if (!\is_array($source) || !\is_string($source['type'] ?? null) || !\is_string($source['url'] ?? null)) {
            return 'source must have a type and url';
        }
        if (strtolower($source['type']) !== 'git') {
            return 'source.type must be git';
        }
        if (!Preg::isMatch('{^(?:https?://|ssh://|git://|[a-z0-9._-]+@[a-z0-9.-]+:[^/])}i', $source['url'])) {
            return 'source.url must be an http(s), ssh or git URL';
        }

        return null;
    }

    /**
     * @param mixed[] $config
     */
    private function getNormalizedVersion(array $config): string
    {
        if (\is_string($config['version_normalized'] ?? null)) {
            return $config['version_normalized'];
        }

        try {
            return (new VersionParser())->normalize((string) ($config['version'] ?? ''));
        } catch (\UnexpectedValueException) {
            return (string) ($config['version'] ?? '');
        }
    }
}
