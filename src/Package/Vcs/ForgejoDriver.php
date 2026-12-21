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

namespace App\Package\Vcs;

use Composer\Pcre\Preg;
use Composer\Util\ForgejoUrl;
use Composer\Util\Http\Response;

/**
 * Falls back to HttpGitDriver instead of the git binary
 */
class ForgejoDriver extends \Composer\Repository\Vcs\ForgejoDriver
{
    protected function setupGitDriver(string $url): void
    {
        $this->gitDriver = new HttpGitDriver(['url' => $url] + $this->repoConfig, $this->io, $this->config, $this->httpDownloader, $this->process);
        $this->gitDriver->initialize();
    }

    /** @var array<mixed>|null */
    private ?array $remoteRepositoryData = null;

    /**
     * The repository as the API returned it, kept for its ids which the parent driver discards
     *
     * @return array<mixed>|null
     */
    public function getRemoteRepositoryData(): ?array
    {
        return $this->remoteRepositoryData;
    }

    public function getOriginHost(): string
    {
        return $this->originUrl;
    }

    /**
     * Finds the root readme whatever its case, as the contents API is case-sensitive and readme.md is common on Forgejo
     */
    public function findReadmeFile(string $identifier): ?string
    {
        if ($this->gitDriver !== null) {
            return null;
        }

        $entries = $this->getContents(ForgejoUrl::create($this->url)->apiUrl.'/contents?ref='.urlencode($identifier))->decodeJson();
        $names = [];
        foreach (\is_array($entries) ? $entries : [] as $entry) {
            if (\is_array($entry) && ($entry['type'] ?? null) === 'file' && \is_string($entry['name'] ?? null) && Preg::isMatch('{^readme(\.md|\.txt)?$}i', $entry['name'], $match)) {
                $names[strtolower($match[1] ?? '')] = $entry['name'];
            }
        }

        return $names['.md'] ?? $names['.txt'] ?? $names[''] ?? null;
    }

    protected function getContents(string $url, bool $fetchingRepoData = false): Response
    {
        $response = parent::getContents($url, $fetchingRepoData);
        if ($fetchingRepoData) {
            $data = $response->decodeJson();
            $this->remoteRepositoryData = \is_array($data) ? $data : null;
        }

        return $response;
    }
}
