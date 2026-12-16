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

use Composer\Util\Http\Response;

/**
 * Falls back to HttpGitDriver instead of the git binary
 */
class GitBitbucketDriver extends \Composer\Repository\Vcs\GitBitbucketDriver
{
    protected function setupFallbackDriver(string $url): void
    {
        $this->fallbackDriver = new HttpGitDriver(['url' => $url] + $this->repoConfig, $this->io, $this->config, $this->httpDownloader, $this->process);
        $this->fallbackDriver->initialize();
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
        // the parent only fetches the repository once it needs the root identifier
        if (null === $this->remoteRepositoryData && null === $this->fallbackDriver) {
            $this->getRootIdentifier();
        }

        return $this->remoteRepositoryData;
    }

    protected function fetchWithOAuthCredentials(string $url, bool $fetchingRepoData = false): Response
    {
        $response = parent::fetchWithOAuthCredentials($url, $fetchingRepoData);
        if ($fetchingRepoData) {
            $data = $response->decodeJson();
            $this->remoteRepositoryData = \is_array($data) ? $data : null;
        }

        return $response;
    }
}
