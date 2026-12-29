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

namespace App\Service;

use App\Entity\Job;
use App\Entity\Package;
use App\Entity\User;
use App\Util\DoctrineTrait;
use Composer\Pcre\Preg;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Seld\Signal\SignalHandler;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class GitHubUserMigrationWorker
{
    use DoctrineTrait;

    public const string HOOK_URL = 'https://packagist.org/api/github';
    public const string HOOK_URL_ALT = 'https://packagist.org/api/update-package';

    public function __construct(
        private LoggerInterface $logger,
        private ManagerRegistry $doctrine,
        private NoPrivateNetworkHttpClient $httpClient,
        private string $githubWebhookSecret,
        private Scheduler $scheduler,
    ) {
    }

    /**
     * @param Job<GitHubUserMigrateJob> $job
     *
     * @return GenericCompletedResult|GitHubMigrationFailedResult|RescheduleResult|GitHubMigrationResult
     */
    public function process(Job $job, SignalHandler $signal): array
    {
        $em = $this->getEM();
        $id = $job->getPayload()['id'];
        $packageRepository = $em->getRepository(Package::class);
        $userRepository = $em->getRepository(User::class);

        $user = $userRepository->find($id);
        if (!$user) {
            $this->logger->info('User is gone, skipping', ['id' => $id]);

            return ['status' => Job::STATUS_COMPLETED, 'message' => 'User was deleted, skipped'];
        }
        if (null === $user->getGithubToken()) {
            $this->logger->info('User has no GitHub token setup, skipping', ['id' => $id]);

            return ['status' => Job::STATUS_FAILED, 'message' => 'User has no GitHub token setup, skipped'];
        }

        try {
            $results = ['hooks_setup' => 0, 'hooks_failed' => [], 'hooks_ok_unchanged' => 0];
            foreach ($packageRepository->getGitHubPackagesByMaintainer($id) as $package) {
                // a co-maintainer's job running in parallel may have renamed it since the list was loaded
                $em->refresh($package);
                $result = $this->setupWebHook($user->getGithubToken(), $package);
                if (\is_array($result)) {
                    $results['hooks_failed'][] = ['package' => $package->getName(), 'reason' => $result['message'], 'reasonIsHtml' => $result['html']];
                } elseif ($result === true) {
                    $results['hooks_setup']++;
                } elseif ($result === false) {
                    $results['hooks_ok_unchanged']++;
                }
                // null result means not processed as not a github-like URL
            }
        } catch (TransportExceptionInterface|DecodingExceptionInterface|HttpExceptionInterface $e) {
            return [
                'status' => Job::STATUS_RESCHEDULE,
                'message' => 'Got error, rescheduling: '.$e->getMessage(),
                'after' => new \DateTimeImmutable('+5 minutes'),
            ];
        }

        return [
            'status' => Job::STATUS_COMPLETED,
            'message' => 'Hooks updated for user '.$user->getUsername(),
            'results' => $results,
        ];
    }

    /**
     * @return bool|array{message: string, html: bool}|null
     */
    public function setupWebHook(string $token, Package $package): bool|array|null
    {
        if (!Preg::isMatch('#^(?:(?:https?|git)://([^/]+)/|git@([^:]+):)(?P<owner>[^/]+)/(?P<repo>.+?)(?:\.git|/)?$#', $package->getRepository(), $match)) {
            return null;
        }

        $this->logger->debug('Updating hooks for package '.$package->getName());

        $repoKey = $match['owner'].'/'.$match['repo'];
        $changed = false;

        try {
            $hooks = $this->getHooks($token, $repoKey);
            $this->logger->debug(\count($hooks).' existing hooks', ['hooks' => $hooks]);

            // rename before touching hooks: a new hook makes GitHub send a ping that would apply the rename again
            if ($hooks) {
                $this->applyRepositoryRename($package, $repoKey, $hooks[0]['url']);
            }

            $legacyHooks = array_values(array_filter(
                $hooks,
                static function (array $hook): bool {
                    return $hook['name'] === 'packagist' && $hook['active'] === true;
                }
            ));
            $currentHooks = array_values(array_filter(
                $hooks,
                static function (array $hook): bool {
                    return $hook['name'] === 'web' && (str_starts_with($hook['config']['url'], self::HOOK_URL) || str_starts_with($hook['config']['url'], self::HOOK_URL_ALT));
                }
            ));
            // sort shorter urls first as that should lead us to find the correct one first
            usort($currentHooks, static function (array $a, array $b): int {
                return \strlen($a['config']['url']) - \strlen($b['config']['url']);
            });

            $this->logger->debug(\count($currentHooks).' current hooks (sorted)', ['hooks' => $currentHooks]);

            $hookData = $this->getGitHubHookData();
            $hasValidHook = false;
            $hookToUpdate = null;
            if ($currentHooks) {
                $hook = $currentHooks[0];
                $expectedConfigWithoutSecret = $hookData['config'];
                $configWithoutSecret = $hook['config'];
                unset($configWithoutSecret['secret'], $expectedConfigWithoutSecret['secret']);

                $needsUpdate = $hook['updated_at'] < '2018-09-04T13:00:00'
                    || $hook['events'] != $hookData['events']
                    || $configWithoutSecret != $expectedConfigWithoutSecret
                    || !$hook['active'];

                // a correct-looking hook on a package not marked auto-updated gets recreated below
                if ($needsUpdate || $package->isAutoUpdated()) {
                    $hasValidHook = true;
                    array_shift($currentHooks);
                    if ($needsUpdate) {
                        $hookToUpdate = $hook;
                    }
                }
            }

            // duplicates must go before the PATCH, as GitHub rejects it with "Hook already exists" while another hook has the same URL
            foreach (array_merge($currentHooks, $legacyHooks) as $hook) {
                $this->logger->debug('Deleting hook '.$hook['id'], ['hook' => $hook]);
                $this->request($token, 'DELETE', 'repos/'.$repoKey.'/hooks/'.$hook['id']);
                $changed = true;
            }

            if ($hookToUpdate !== null) {
                $this->logger->debug('Updating hook '.$hookToUpdate['id']);
                $this->request($token, 'PATCH', 'repos/'.$repoKey.'/hooks/'.$hookToUpdate['id'], $hookData);
                $changed = true;
            }

            if (!$hasValidHook) {
                $this->logger->debug('Creating hook');
                $resp = $this->request($token, 'POST', 'repos/'.$repoKey.'/hooks', $hookData);
                if ($resp->getStatusCode() === 201) {
                    $hook = $resp->toArray();
                    if (!$hooks) {
                        $this->applyRepositoryRename($package, $repoKey, $hook['url']);
                    }
                    $hooks[] = $hook;
                    $changed = true;
                }
            }
        } catch (HttpExceptionInterface $e) {
            if ($failure = $this->isAcceptableException($e)) {
                $this->logger->debug($failure['message']);

                return $failure;
            }

            $this->logger->error('Rejected GitHub hook request', ['response' => (string) $e->getResponse()->getContent(false)]);

            throw $e;
        }

        return $changed;
    }

    private function applyRepositoryRename(Package $package, string $repoKey, string $hookUrl): void
    {
        if (Preg::isMatch('{^https://api\.github\.com/repos/'.$repoKey.'/hooks/}', $hookUrl) || !Preg::isMatchStrictGroups('{https://api\.github\.com/repos/([^/]+/[^/]+)/hooks}', $hookUrl, $match)) {
            return;
        }

        $package->setRepository('https://github.com/'.$match[1]);
        $this->getEM()->persist($package);
        $this->getEM()->flush();

        if (!$package->isFrozen()) {
            $this->scheduler->scheduleUpdate($package, 'github hook migration', updateSourceDistUrl: true, forceDump: true);
        }
    }

    public function deleteWebHook(string $token, Package $package): bool
    {
        if (!Preg::isMatch('#^(?:(?:https?|git)://([^/]+)/|git@([^:]+):)(?P<owner>[^/]+)/(?P<repo>.+?)(?:\.git|/)?$#', $package->getRepository(), $match)) {
            return true;
        }

        $this->logger->debug('Deleting hooks for package '.$package->getName());

        $repoKey = $match['owner'].'/'.$match['repo'];

        try {
            $hooks = $this->getHooks($token, $repoKey);

            foreach ($hooks as $hook) {
                if ($hook['name'] === 'web' && str_starts_with($hook['config']['url'], self::HOOK_URL)) {
                    $this->logger->debug('Deleting hook '.$hook['id'], ['hook' => $hook]);
                    $this->request($token, 'DELETE', 'repos/'.$repoKey.'/hooks/'.$hook['id']);
                }
            }
        } catch (HttpExceptionInterface $e) {
            if ($failure = $this->isAcceptableException($e)) {
                $this->logger->debug($failure['message']);

                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * @return array<int, array{
     *     id: int,
     *     name: string,
     *     active: bool,
     *     events: string[],
     *     config: array{
     *         url: string,
     *         content_type: string,
     *         secret: string,
     *         insecure_ssl: numeric-string|int
     *     },
     *     updated_at: string,
     *     url: string
     * }>
     */
    private function getHooks(string $token, string $repoKey): array
    {
        $hooks = [];
        $page = '';

        do {
            $resp = $this->request($token, 'GET', 'repos/'.$repoKey.'/hooks'.$page);
            $hooks = array_merge($hooks, $resp->toArray());
            $hasNext = false;
            foreach ($resp->getHeaders()['link'] ?? [] as $header) {
                if (Preg::isMatch('{<https://api.github.com/resource?page=(?P<page>\d+)>; rel="next"}', $header, $match)) {
                    $hasNext = true;
                    $page = '?page='.$match['page'];
                }
            }
        } while ($hasNext);

        return $hooks;
    }

    /**
     * @param array<int|string, mixed>|null $json
     */
    private function request(string $token, string $method, string $url, ?array $json = null): ResponseInterface
    {
        $opts = [
            'headers' => ['Accept: application/vnd.github.v3+json', 'Authorization: token '.$token],
        ];

        if ($json) {
            $opts['json'] = $json;
        }

        return $this->httpClient->request($method, 'https://api.github.com/'.$url, $opts);
    }

    /**
     * @return array{
     *     name: string,
     *     config: array{
     *         url: string,
     *         content_type: string,
     *         secret: string,
     *         insecure_ssl: int
     *     },
     *     events: string[],
     *     active: bool
     * }
     */
    private function getGitHubHookData(): array
    {
        return [
            'name' => 'web',
            'config' => [
                'url' => self::HOOK_URL,
                'content_type' => 'json',
                'secret' => $this->githubWebhookSecret,
                'insecure_ssl' => 0,
            ],
            'events' => [
                'push',
                'repository_advisory',
            ],
            'active' => true,
        ];
    }

    /**
     * @return array{message: string, html: bool}|false
     */
    private function isAcceptableException(HttpExceptionInterface $e): array|false
    {
        $message = $e->getResponse()->toArray(false)['message'];

        // repo not found probably means the user does not have admin access to it on github
        if ($e->getCode() === 404) {
            return ['message' => 'GitHub user has no admin access to the repository, or Packagist was not granted access to the organization (<a href="https://github.com/settings/connections/applications/a059f127e1c09c04aa5a">check here</a>)', 'html' => true];
        }

        if ($e->getCode() === 403 && str_contains($message, 'Repository was archived so is read-only')) {
            return ['message' => 'The repository is archived and read-only', 'html' => false];
        }

        if ($e->getCode() === 403) {
            return ['message' => (string) $message, 'html' => false];
        }

        if ($e->getCode() === 451) {
            return ['message' => 'GitHub has blocked access to the repository, for example after a DMCA takedown', 'html' => false];
        }

        if ($e->getCode() === 401 && str_contains($message, 'Bad credentials')) {
            return ['message' => 'Invalid credentials to access this repository', 'html' => false];
        }

        return false;
    }
}
