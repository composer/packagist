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

namespace App\Controller;

use App\Audit\VersionDeletionReason;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\SecurityAdvisory;
use App\Entity\User;
use App\Entity\Version;
use App\Model\DownloadManager;
use App\Model\MaintainerAdditionRateLimitedException;
use App\Model\MaintainerChangeException;
use App\Model\PackageManager;
use App\Model\ProviderManager;
use App\Model\VersionIdCache;
use App\Package\BranchDeletionHandler;
use App\Package\BranchDeletionOutcome;
use App\Package\RemoteRepositoryIdentity;
use App\Security\Voter\PackageActions;
use App\Service\FallbackGitHubAuthProvider;
use App\Service\GitHubUserMigrationWorker;
use App\Service\Scheduler;
use App\Util\UserAgentParser;
use Composer\Package\Version\VersionParser;
use Composer\Pcre\Preg;
use DataDog\DogStatsd as StatsDClient;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 */
class ApiController extends Controller
{
    private const COMPOSER_VERSIONS_URL = 'https://getcomposer.org/versions';

    private const REGEXES = [
        'gitlab' => '{^(?:ssh://git@|https?://|git://|git@)?(?P<host>[a-z0-9.-]+)(?::[0-9]+/|[:/])(?P<path>[\w.-]+(?:/[\w.-]+?)+)(?:\.git|/)?$}i',
        'any' => '{^(?:ssh://git@|https?://|git://|git@)?(?P<host>[a-z0-9.-]+)(?::[0-9]+/|[:/])(?P<path>[\w.-]+(?:/[\w.-]+?)*)(?:\.git|/)?$}i',
        'bitbucket_push' => '{^(?:https?://|git://|git@)?(?:api\.)?(?P<host>bitbucket\.org)[/:](?P<path>[\w.-]+/[\w.-]+?)(?:\.git)?/?$}i',
        'bitbucket_hook' => '{^(?:https?://|git://|git@)?(?P<host>bitbucket\.org)[/:](?P<path>[\w.-]+/[\w.-]+?)(?:\.git)?/?$}i',
    ];

    public function __construct(
        private Scheduler $scheduler,
        private LoggerInterface $logger,
        private HttpClientInterface $httpClient,
        private readonly FallbackGitHubAuthProvider $fallbackGitHubAuthProvider,
        private readonly BranchDeletionHandler $branchDeletionHandler,
    ) {
    }

    #[Route(path: '/packages.json', name: 'packages', defaults: ['_format' => 'json'], methods: ['GET'])]
    public function packagesAction(string $webDir): Response
    {
        // fallback if any of the dumped files exist
        $rootJson = $webDir.'/packages_root.json';
        if (file_exists($rootJson)) {
            return new BinaryFileResponse($rootJson);
        }
        $rootJson = $webDir.'/packages.json';
        if (file_exists($rootJson)) {
            return new BinaryFileResponse($rootJson);
        }

        $this->logger->alert('packages.json is missing and the fallback controller is being hit, you need to use bin/console packagist:dump-v2');

        return new Response('Horrible misconfiguration or the dumper script messed up, you need to use bin/console packagist:dump-v2', Response::HTTP_NOT_FOUND);
    }

    /**
     * Proxies https://getcomposer.org/versions so that systems which can only reach
     * packagist.org are still able to read Composer's version metadata.
     *
     * The response is cached at the CDN edge via s-maxage as this data changes rarely.
     */
    #[Route(path: '/api/composer-versions', name: 'composer_versions', defaults: ['_format' => 'json'], methods: ['GET'])]
    public function composerVersionsAction(): Response
    {
        try {
            $upstream = $this->httpClient->request('GET', self::COMPOSER_VERSIONS_URL);
            if ($upstream->getStatusCode() !== 200) {
                throw new \RuntimeException('Unexpected status code '.$upstream->getStatusCode());
            }
            $contents = $upstream->getContent();
        } catch (\Throwable $e) {
            $this->logger->error('Failed to proxy '.self::COMPOSER_VERSIONS_URL, ['exception' => $e]);

            return new JsonResponse(['status' => 'error', 'message' => 'Failed to fetch upstream version data, please try again later.'], Response::HTTP_BAD_GATEWAY);
        }

        $response = new Response($contents, Response::HTTP_OK, ['Content-Type' => 'application/json']);
        $response->setSharedMaxAge(900);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    #[Route(path: '/api/create-package', name: 'generic_create', defaults: ['_format' => 'json'], methods: ['POST'])]
    #[IsGranted(PackageActions::Create->value)]
    public function createPackageAction(Request $request, PackageManager $packageManager, GitHubUserMigrationWorker $githubUserMigrationWorker, RouterInterface $router, ValidatorInterface $validator, #[CurrentUser] User $user): JsonResponse
    {
        $payload = json_decode((string) $request->request->get('payload'), true);
        if (!$payload && 'json' === $request->getContentTypeFormat()) {
            $payload = json_decode($request->getContent(), true);
        }

        if (!$payload || !\is_array($payload)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Missing payload parameter'], Response::HTTP_NOT_ACCEPTABLE);
        }
        if (isset($payload['repository']['url']) && \is_string($payload['repository']['url'])) { // supported for BC
            $url = $payload['repository']['url'];
        } elseif (isset($payload['repository']) && \is_string($payload['repository'])) {
            $url = $payload['repository'];
        } else {
            return new JsonResponse(['status' => 'error', 'message' => '{repository: string} expected in payload'], Response::HTTP_NOT_ACCEPTABLE);
        }

        $package = new Package();
        $package->addMaintainer($user);
        $package->setRepository($url);
        $errors = $validator->validate($package, groups: ['Default', 'Create']);
        if (\count($errors) > 0) {
            $errorArray = [];
            foreach ($errors as $error) {
                $errorArray[$error->getPropertyPath()] = $error->getMessage();
            }

            return new JsonResponse(['status' => 'error', 'message' => $errorArray], Response::HTTP_NOT_ACCEPTABLE);
        }
        try {
            if (!$packageManager->create($package)) {
                return new JsonResponse(['status' => 'error', 'message' => ['repository' => 'A package with the name '.$package->getName().' already exists.']], Response::HTTP_NOT_ACCEPTABLE);
            }

            if ($user->getGithubToken()) {
                $githubUserMigrationWorker->setupWebHook($user->getGithubToken(), $package);
            }
        } catch (\Exception $e) {
            $this->logger->critical('Unable to create package', ['exception' => $e]);

            return new JsonResponse(['status' => 'error', 'message' => 'Error saving package'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => 'success'], Response::HTTP_ACCEPTED);
    }

    /**
     * The GitHub events that can move a tag or a branch, or rename the repository. Everything else a
     * hook can subscribe to (workflow runs, checks, comments, stars, ...) has nothing to crawl. ping is
     * kept as it is what marks a newly set up hook's package as auto-updated.
     */
    private const GITHUB_HOOK_EVENTS = ['push', 'create', 'delete', 'release', 'repository', 'ping'];

    #[Route(path: '/api/update-package', name: 'generic_postreceive', defaults: ['_format' => 'json'], methods: ['POST'])]
    #[Route(path: '/api/github', name: 'github_postreceive', defaults: ['_format' => 'json'], methods: ['POST'])]
    #[Route(path: '/api/bitbucket', name: 'bitbucket_postreceive', defaults: ['_format' => 'json'], methods: ['POST'])]
    public function updatePackageAction(Request $request, string $githubWebhookSecret, StatsDClient $statsd, #[CurrentUser] ?User $user): JsonResponse
    {
        // a user hook set to "send me everything" turned every workflow run and comment into a crawl
        $event = $request->headers->get('X-GitHub-Event');
        // a maintainer's own hook signs with their API token and only ever triggered updates, so it is ignored below
        if ('repository_advisory' === $event && $this->isSignedByPackagistHook($request, $githubWebhookSecret)) {
            return $this->receiveRepositoryAdvisoryHook($request, $statsd);
        }
        if (null !== $event && !\in_array($event, self::GITHUB_HOOK_EVENTS, true)) {
            $statsd->increment('update_pkg_api.ignored', tags: ['reason' => 'github_event']);

            return new JsonResponse(['status' => 'success', 'message' => 'Ignored '.$event.' event, only '.implode(', ', self::GITHUB_HOOK_EVENTS).' events trigger an update'], Response::HTTP_OK);
        }

        // parse the payload
        $payload = $request->headers->has('X-Hub-Signature-256')
            ? self::decodeSignedBody($request)
            : json_decode((string) $request->request->get('payload'), true);
        if (!$payload && 'json' === $request->getContentTypeFormat()) {
            $payload = json_decode($request->getContent(), true);
        }

        // an org-level ping carries no repository
        if ('ping' === $event && !isset($payload['repository']['url'])) {
            return new JsonResponse(['status' => 'success', 'message' => 'Ignored ping event without a repository'], Response::HTTP_OK);
        }

        if (!$payload || !\is_array($payload)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Missing payload parameter'], Response::HTTP_NOT_ACCEPTABLE);
        }

        $deletedBranch = self::getDeletedBranch($event, $payload);

        if (isset($payload['project']['git_http_url'])) { // gitlab event payload
            $urlRegex = self::REGEXES['gitlab'];
            $url = $payload['project']['git_http_url'];
            $remoteId = null;
        } elseif (isset($payload['repository']) && \is_string($payload['repository'])) { // anything hook
            $urlRegex = self::REGEXES['any'];
            $url = $payload['repository'];
            $remoteId = null;
        } elseif (isset($payload['repository']['url']) && \is_string($payload['repository']['url'])) { // github hook
            $urlRegex = self::REGEXES['any'];
            $url = $payload['repository']['url'];
            $remoteId = isset($payload['repository']['id']) && (\is_string($payload['repository']['id']) || \is_int($payload['repository']['id'])) ? $payload['repository']['id'] : null;
        } elseif (isset($payload['repository']['links']['html']['href'])) { // bitbucket push event payload
            $urlRegex = self::REGEXES['bitbucket_push'];
            $url = $payload['repository']['links']['html']['href'];
            $remoteId = null;
        } elseif (isset($payload['canon_url']) && isset($payload['repository']['absolute_url'])) { // bitbucket post hook (deprecated)
            $urlRegex = self::REGEXES['bitbucket_hook'];
            $url = $payload['canon_url'].$payload['repository']['absolute_url'];
            $remoteId = null;
        } else {
            return new JsonResponse(['status' => 'error', 'message' => 'Missing or invalid payload'], Response::HTTP_NOT_ACCEPTABLE);
        }

        $statsd->increment('update_pkg_api');

        $url = str_replace('https://api.github.com/repos', 'https://github.com', $url);

        return $this->receiveUpdateRequest($request, $user, $url, $urlRegex, $remoteId, $githubWebhookSecret, $statsd, $deletedBranch);
    }

    /**
     * The branch a GitHub push or delete event reports as deleted, if any. Tag deletions are left
     * to a regular update as stable versions are only ever soft-deleted.
     *
     * @param array<mixed> $payload
     */
    private static function getDeletedBranch(?string $event, array $payload): ?string
    {
        $ref = $payload['ref'] ?? null;
        if (!\is_string($ref)) {
            return null;
        }

        if ('push' === $event && true === ($payload['deleted'] ?? false) && str_starts_with($ref, 'refs/heads/')) {
            $ref = substr($ref, \strlen('refs/heads/'));
        } elseif ('delete' !== $event || 'branch' !== ($payload['ref_type'] ?? null)) {
            return null;
        }

        return '' === $ref ? null : $ref;
    }

    #[Route(path: '/api/packages/{package}', name: 'api_edit_package', requirements: ['package' => Package::PACKAGE_NAME_REGEX], defaults: ['_format' => 'json'], methods: ['PUT'])]
    #[IsGranted(PackageActions::Edit->value, subject: 'package')]
    public function editPackageAction(Request $request, #[MapEntity(mapping: ['package' => 'name'])] Package $package, ValidatorInterface $validator, StatsDClient $statsd): JsonResponse
    {
        $statsd->increment('edit_package_api');

        $payload = json_decode((string) $request->request->get('payload'), true);
        if (!$payload && 'json' === $request->getContentTypeFormat()) {
            $payload = json_decode($request->getContent(), true);
        }

        if (!isset($payload['repository']) || !\is_string($payload['repository'])) {
            return new JsonResponse(['status' => 'error', 'message' => '{repository: string} expected in request body'], Response::HTTP_NOT_ACCEPTABLE);
        }

        $package->setRepository($payload['repository']);

        $errors = $validator->validate($package, null, ['Update']);
        if (\count($errors) > 0) {
            $errorArray = [];
            foreach ($errors as $error) {
                $errorArray[$error->getPropertyPath()] = $error->getMessage();
            }

            return new JsonResponse(['status' => 'error', 'message' => $errorArray], Response::HTTP_NOT_ACCEPTABLE);
        }

        $package->setCrawledAt(null);

        $em = $this->getEM();
        $em->persist($package);
        $em->flush();

        return new JsonResponse(['status' => 'success'], Response::HTTP_OK);
    }

    #[Route(path: '/api/packages/{package}/maintainers/{username}', name: 'api_add_maintainer', requirements: ['package' => Package::PACKAGE_NAME_REGEX, 'username' => '[^/]+'], defaults: ['_format' => 'json'], methods: ['PUT'])]
    #[IsGranted(PackageActions::AddMaintainer->value, subject: 'package')]
    public function addMaintainerAction(#[MapEntity(mapping: ['package' => 'name'])] Package $package, string $username, PackageManager $packageManager, StatsDClient $statsd, #[CurrentUser] User $user): JsonResponse
    {
        $statsd->increment('add_maintainer_api');

        $maintainer = $this->findUserByUsername($username);
        if (!$maintainer?->isAccountActive()) {
            return new JsonResponse(['status' => 'error', 'message' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        try {
            if ($packageManager->addMaintainer($package, $maintainer, $user)) {
                $this->getEM()->flush();
            }
        } catch (MaintainerAdditionRateLimitedException $e) {
            return new JsonResponse(['status' => 'error', 'message' => $e->getMessage()], Response::HTTP_TOO_MANY_REQUESTS);
        } catch (MaintainerChangeException $e) {
            return new JsonResponse(['status' => 'error', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['status' => 'success'], Response::HTTP_OK);
    }

    #[Route(path: '/api/packages/{package}/maintainers/{username}', name: 'api_remove_maintainer', requirements: ['package' => Package::PACKAGE_NAME_REGEX, 'username' => '[^/]+'], defaults: ['_format' => 'json'], methods: ['DELETE'])]
    #[IsGranted(PackageActions::RemoveMaintainer->value, subject: 'package')]
    public function removeMaintainerAction(#[MapEntity(mapping: ['package' => 'name'])] Package $package, string $username, PackageManager $packageManager, StatsDClient $statsd, #[CurrentUser] User $user): JsonResponse
    {
        $statsd->increment('remove_maintainer_api');

        $maintainer = $this->findUserByUsername($username);
        if (!$maintainer) {
            return new JsonResponse(['status' => 'error', 'message' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        try {
            if ($packageManager->removeMaintainer($package, $maintainer, $user)) {
                $this->getEM()->flush();
            }
        } catch (MaintainerChangeException $e) {
            return new JsonResponse(['status' => 'error', 'message' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['status' => 'success'], Response::HTTP_OK);
    }

    private function findUserByUsername(string $username): ?User
    {
        return $this->getEM()->getRepository(User::class)->findOneBy(['usernameCanonical' => mb_strtolower($username)]);
    }

    #[Route(path: '/api/packages/{package}/versions/{version}', name: 'api_delete_package_version', requirements: ['package' => Package::PACKAGE_NAME_REGEX, 'version' => '.+'], defaults: ['_format' => 'json'], methods: ['DELETE'])]
    #[IsGranted(PackageActions::DeleteVersion->value, subject: 'package')]
    public function deletePackageVersionAction(#[MapEntity(mapping: ['package' => 'name'])] Package $package, string $version, StatsDClient $statsd, #[CurrentUser] User $user): Response
    {
        $statsd->increment('delete_package_version_api');

        try {
            $normalizedVersion = new VersionParser()->normalize($version);
        } catch (\UnexpectedValueException) {
            $normalizedVersion = null;
        }

        $repo = $this->getEM()->getRepository(Version::class);
        $packageVersion = $normalizedVersion !== null ? $repo->findOneBy(['package' => $package, 'normalizedVersion' => $normalizedVersion]) : null;
        // re-deleting a pulled version would overwrite its deletion reason, possibly an admin's
        if (!$packageVersion || $packageVersion->isSoftDeleted()) {
            return new JsonResponse(['status' => 'error', 'message' => 'Version '.$version.' not found'], 404);
        }

        $this->getEM()->wrapInTransaction(static function () use ($repo, $packageVersion, $user): void {
            if ($packageVersion->isDevelopment()) {
                $repo->remove($packageVersion);
            } else {
                $repo->softDelete($packageVersion, VersionDeletionReason::DeletedByMaintainer, null, null, $user);
            }
        });

        return new Response(null, 204);
    }

    #[Route(path: '/jobs/{id}', name: 'get_job', requirements: ['id' => '[a-f0-9]+'], defaults: ['_format' => 'json'], methods: ['GET'])]
    public function getJobAction(string $id, StatsDClient $statsd): JsonResponse
    {
        $statsd->increment('get_job_api');

        return new JsonResponse($this->scheduler->getJobStatus($id), Response::HTTP_OK);
    }

    /**
     * Expects a json like:
     *
     * {
     *     "downloads": [
     *         {"name": "foo/bar", "version": "1.0.0.0"},
     *         // ...
     *     ]
     * }
     *
     * The version must be the normalized one.
     */
    #[Route(path: '/downloads/', name: 'track_download_batch', defaults: ['_format' => 'json'], methods: ['POST'])]
    public function trackDownloadsAction(Request $request, StatsDClient $statsd, string $trustedIpHeader, DownloadManager $downloadManager, VersionIdCache $versionIdCache): JsonResponse
    {
        $contents = json_decode($request->getContent(), true);
        $invalidInputs = static function ($item) {
            return !isset($item['name'], $item['version']);
        };

        if (!\is_array($contents) || !isset($contents['downloads']) || !\is_array($contents['downloads']) || array_filter($contents['downloads'], $invalidInputs)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Invalid request format, must be a json object containing a downloads key filled with an array of name/version objects'], Response::HTTP_OK);
        }

        $ip = $request->headers->get('X-'.$trustedIpHeader);
        if (!$ip) {
            $ip = $request->getClientIp();
        }

        $payload = $versionIdCache->augmentDownloadPayloadWithIds($contents['downloads']);

        $distsDownloaded = [
            'tracked' => 0, // installs composer-tracked
            'downloaded' => 0, // files downloaded
            'cached' => 0, // files served from cache
            'bytes' => 0, // total bytes downloaded
            'untracked' => 0, // installs not-tracked
        ];
        $jobs = $failed = [];
        foreach ($payload as $package) {
            if (!isset($package['id'], $package['vid'])) {
                $failed[] = $package;
                continue;
            }

            $jobs[$package['id']] = ['id' => $package['id'], 'vid' => $package['vid'], 'minor' => $this->extractMinorVersion($package['version'])];
            if (isset($package['downloaded'])) {
                $distsDownloaded['tracked']++;
                if (\is_int($package['downloaded'])) {
                    $distsDownloaded['downloaded']++;
                    $distsDownloaded['bytes'] += $package['downloaded'];
                    $statsd->histogram('dist_dls.bytes_per_pkg', $package['downloaded']);
                } elseif (false === $package['downloaded']) {
                    $distsDownloaded['cached']++;
                } elseif ('?' === $package['downloaded']) {
                    $distsDownloaded['downloaded']++;
                }
            } else {
                $distsDownloaded['untracked']++;
            }
        }
        $jobs = array_values($jobs);

        foreach (array_filter($distsDownloaded) as $stat => $incrBy) {
            $statsd->increment('dist_dls.'.$stat, value: (int) $incrBy);
        }

        if ($jobs) {
            if (!$request->headers->get('User-Agent')) {
                $this->logger->warning('Missing UA for '.$request->getContent().' (from '.$request->getClientIp().')');
                $statsd->increment('installs.missing-ua');

                return new JsonResponse(['status' => 'success'], Response::HTTP_CREATED);
            }

            $uaParser = new UserAgentParser($request->headers->get('User-Agent'));
            if ($uaParser->getComposerVersion() && $uaParser->getPhpMinorVersion() && $uaParser->getComposerMajorVersion()) {
                $downloadManager->addDownloads($jobs, $ip ?? '', $uaParser->getPhpMinorVersion(), $uaParser->getPhpMinorPlatformVersion() ?: $uaParser->getPhpMinorVersion());
            }
        }

        if ($failed) {
            return new JsonResponse(['status' => 'partial', 'message' => 'Packages '.json_encode($failed).' not found'], Response::HTTP_OK);
        }

        return new JsonResponse(['status' => 'success'], Response::HTTP_CREATED);
    }

    private function extractMinorVersion(string $version): string
    {
        return Preg::replace('{^(\d+\.\d+).*}', '$1', $version);
    }

    #[Route(path: '/api/security-advisories/', name: 'api_security_advisories', defaults: ['_format' => 'json'], methods: ['GET', 'POST'])]
    public function securityAdvisoryAction(Request $request, ProviderManager $providerManager, StatsDClient $statsd): JsonResponse
    {
        if ($resp = $this->blockAbusers($request)) {
            return $resp;
        }

        if ($request->headers->get('User-Agent') === 'GuzzleHttp/7' && \in_array($request->getClientIp(), [
            '168.243.26.34', '52.20.173.197', '78.46.106.56', '178.79.183.158', '77.135.173.242', '139.255.192.18', '188.40.28.3', '18.157.117.165', '15.188.186.192', '54.72.75.192',
            '81.196.171.134', '52.51.253.125', '138.199.6.240', '103.217.209.214', '3.75.82.169', '65.109.33.73', '185.118.121.6', '34.233.255.120', '2a01:4f8:c013:37fb::1', '23.21.44.77',
            '4.182.131.232', '185.11.255.148', '3.65.203.52', '178.22.124.147', '131.175.200.52', '80.193.72.14', '2a02:4780:d:7d90::1', '34.200.24.102', '52.72.37.76', '116.203.120.12',
            '80.65.238.52', '146.177.71.160', '18.153.179.13', '3.123.161.63', '54.147.71.92', '44.197.170.214', '51.15.252.215', '2a03:b0c0:2:d0::d4c:4001',
        ], true)
        ) {
            return new JsonResponse('Please use a proper user agent with contact information to use our API', Response::HTTP_TOO_MANY_REQUESTS, ['Retry-After' => 31536000]);
        }

        $packagesInput = $request->request->all()['packages'] ?? $request->query->all()['packages'] ?? null;
        $packageNames = array_filter((array) $packagesInput, static fn ($name) => \is_string($name) && $name !== '');

        if ((!$request->query->has('updatedSince') && $packagesInput === null) || (!$packageNames && $packagesInput !== null)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Missing array of package names as the "packages" parameter'], Response::HTTP_BAD_REQUEST);
        }

        $updatedSince = $request->query->getInt('updatedSince', 0);
        if ($updatedSince > time() + 60) {
            return new JsonResponse(['status' => 'error', 'message' => 'Invalid updatedSince parameter: timestamp is in the future.'], Response::HTTP_BAD_REQUEST);
        }
        if ($updatedSince < 0) {
            return new JsonResponse(['status' => 'error', 'message' => 'Invalid updatedSince parameter: timestamp should not be negative.'], Response::HTTP_BAD_REQUEST);
        }
        if ($updatedSince > 0 && \count($packageNames) > 0) {
            return new JsonResponse(['status' => 'error', 'message' => 'Pass only one of "updatedSince" OR "packages" parameters, they cannot be provided together.'], Response::HTTP_BAD_REQUEST);
        }
        if (!array_is_list($packageNames)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Pass an array of package names as the "packages" parameter, e.g. packages[]=foo/bar&packages[]=baz/qux'], Response::HTTP_BAD_REQUEST);
        }

        $statsd->increment('advisory_api');

        // resolve Package-URL to package names https://github.com/package-url/purl-spec/blob/main/PURL-SPECIFICATION.rst
        $packageNames = array_map(
            static fn ($name) => Preg::replace('{^pkg:/?/?composer/([^/]+/[^/@?]+).*}', '$1', $name),
            $packageNames
        );

        $advisories = $this->getEM()->getRepository(SecurityAdvisory::class)->searchSecurityAdvisories($packageNames, $updatedSince);
        $response = ['advisories' => $advisories];

        // Ensure known packages are returned even if no advisory is present to ensure they do not get retried by composer in lower prio repos
        // Do a max of 1000 packages to prevent abuse
        $packagesToCheck = \array_slice($packageNames, 0, 1000);
        $packageExists = $providerManager->packagesExist($packagesToCheck);

        foreach ($packagesToCheck as $name) {
            if (!isset($response['advisories'][$name]) && ($packageExists[strtolower($name)] ?? false)) {
                $response['advisories'][$name] = [];
            }
        }

        foreach ($response['advisories'] as $packageName => $packageAdvisories) {
            $response['advisories'][$packageName] = array_values($packageAdvisories);
        }

        return new JsonResponse($response, Response::HTTP_OK);
    }

    /**
     * The hook Packagist sets up reports advisories as the repository publishes them, so they do not wait for
     * the next update. Edits and withdrawals send no event and are picked up by updates.
     */
    private function receiveRepositoryAdvisoryHook(Request $request, StatsDClient $statsd): JsonResponse
    {
        $payload = self::decodeSignedBody($request);
        if (!\is_array($payload) || ($payload['action'] ?? null) !== 'published') {
            return new JsonResponse(['status' => 'success', 'message' => 'Ignored repository advisory event, only published advisories are fetched'], Response::HTTP_OK);
        }
        if (!\is_int($payload['repository']['id'] ?? null)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Missing or invalid payload'], Response::HTTP_NOT_ACCEPTABLE);
        }

        $packages = $this->getEM()->getRepository(Package::class)->findBy(['remoteId' => 'github.com/'.$payload['repository']['id'], 'frozen' => null]);
        if (!$packages) {
            return new JsonResponse(['status' => 'error', 'message' => 'Could not find a package that matches this request'], Response::HTTP_NOT_FOUND);
        }

        // the fetch covers every package of the repository
        $job = $this->scheduler->scheduleRepositorySecurityAdvisories($packages[0]);
        $statsd->increment('update_pkg_api.repository_advisory');

        return new JsonResponse(['status' => 'success', 'jobs' => [$job->getId()]], Response::HTTP_ACCEPTED);
    }

    /**
     * Only the raw body is signed, so neither Content-Type nor the parsed form may decide what the payload is
     */
    private static function decodeSignedBody(Request $request): mixed
    {
        $body = $request->getContent();

        return json_decode(str_starts_with($body, 'payload=') ? urldecode(substr($body, \strlen('payload='))) : $body, true);
    }

    private function isSignedByPackagistHook(Request $request, string $githubWebhookSecret): bool
    {
        $sig = Preg::isMatch('{^sha256=(?P<hex>[0-9a-f]{64})$}i', (string) $request->headers->get('X-Hub-Signature-256'), $sigMatch) ? strtolower($sigMatch['hex']) : '';

        return hash_equals(hash_hmac('sha256', $request->getContent(), $githubWebhookSecret), $sig);
    }

    /**
     * Perform the package update
     *
     * @param string                  $url      the repository's URL (deducted from the request)
     * @param value-of<self::REGEXES> $urlRegex the regex used to split the user packages into domain and path
     */
    protected function receiveUpdateRequest(Request $request, ?User $apiUser, string $url, string $urlRegex, string|int|null $remoteId, string $githubWebhookSecret, StatsDClient $statsd, ?string $deletedBranch = null): JsonResponse
    {
        // try to parse the URL first to avoid the DB lookup on malformed requests
        if (!Preg::isMatchStrictGroups($urlRegex, $url, $match)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Could not parse payload repository URL'], Response::HTTP_NOT_ACCEPTABLE);
        }

        if ($remoteId) {
            $remoteId = $match['host'].'/'.$remoteId;
        }

        $packages = null;
        $movedPackageIds = null;
        $user = null;
        // only API token callers go through the voter, the signature-verified hooks decided above
        $voteOnBranchDeletion = false;
        $autoUpdated = Package::AUTO_MANUAL_HOOK;
        $receiveType = 'manual';
        $source = 'unknown';

        // manual hook set up with user API token as secret
        if ($match['host'] === 'github.com' && $request->getContent() && $request->query->has('username') && $request->headers->has('X-Hub-Signature-256')) {
            $username = $request->query->getString('username');
            $sig = $request->headers->get('X-Hub-Signature-256');
            $user = $this->getEM()->getRepository(User::class)->findOneBy(['usernameCanonical' => $username]);
            if ($sig && $user && $user->isAccountActive()) {
                $sig = Preg::isMatch('{^sha256=(?P<hex>[0-9a-f]{64})$}i', $sig, $sigMatch) ? strtolower($sigMatch['hex']) : '';
                $expected = hash_hmac('sha256', $request->getContent(), $user->getApiToken());
                $source = 'manual_github_hook';
                $mainTokenMatches = hash_equals($expected, $sig);
                if ($mainTokenMatches || hash_equals(hash_hmac('sha256', $request->getContent(), $user->getSafeApiToken()), $sig)) {
                    [$packages, $movedPackageIds] = $this->findGitHubPackagesByRepository($match['path'], (string) $remoteId, $user);
                    $autoUpdated = Package::AUTO_GITHUB_HOOK;
                    $receiveType = 'github_user_secret';
                    $statsd->increment('update_pkg_api.success', tags: ['mode' => 'github_user_secret']);
                    // the safe token is documented as leak-tolerant, so it may schedule a crawl but never delete
                    if (!$mainTokenMatches) {
                        $deletedBranch = null;
                    }
                } else {
                    $statsd->increment('update_pkg_api.failed', tags: ['reason' => 'invalid_user_sig']);

                    return new JsonResponse(['status' => 'error', 'message' => 'Secret should be the Packagist API Token for the Packagist user "'.$username.'". Signature verification failed.'], Response::HTTP_FORBIDDEN);
                }
            } else {
                $user = null;
            }
        }

        if (!$user) {
            // find the user
            $user = $apiUser;
            if ($user) {
                $source = 'manual_hook ('.$user->getUsername().' @ '.$request->getPathInfo().')';
                $voteOnBranchDeletion = true;
            }
        }

        if (!$user && $match['host'] === 'github.com' && $request->getContent()) {
            $sig = $request->headers->get('X-Hub-Signature-256');
            if ($sig) {
                $sig = Preg::isMatch('{^sha256=(?P<hex>[0-9a-f]{64})$}i', $sig, $sigMatch) ? strtolower($sigMatch['hex']) : '';
                $expected = hash_hmac('sha256', $request->getContent(), $githubWebhookSecret);
                $source = 'github_official_hook';

                if (hash_equals($expected, $sig)) {
                    [$packages, $movedPackageIds] = $this->findGitHubPackagesByRepository($match['path'], (string) $remoteId);
                    $autoUpdated = Package::AUTO_GITHUB_HOOK;
                    $receiveType = 'github_auto';
                    $statsd->increment('update_pkg_api.success', tags: ['mode' => 'github_auto']);
                } else {
                    $statsd->increment('update_pkg_api.failed', tags: ['reason' => 'invalid_gh_sig']);

                    return new JsonResponse(['status' => 'error', 'message' => 'Invalid github signature. Delete this webhook and recreate it using the manual account sync trigger from https://packagist.org/about#how-to-update-packages'], Response::HTTP_FORBIDDEN);
                }
            }
        }

        if (!$packages) {
            if (!$user) {
                $statsd->increment('update_pkg_api.failed', tags: ['reason' => 'no_user_found']);

                return new JsonResponse(['status' => 'error', 'message' => 'Missing or invalid username/apiToken in request'], Response::HTTP_FORBIDDEN);
            }

            // try to find the user package
            $packages = $this->findPackagesByUrl($user, $url, $urlRegex);
            if ($packages) {
                $statsd->increment('update_pkg_api.success', tags: ['mode' => 'manual_hook']);
            }
        }

        if (!$packages) {
            $statsd->increment('update_pkg_api.failed', tags: ['reason' => 'no_package_found']);

            return new JsonResponse(['status' => 'error', 'message' => 'Could not find a package that matches this request (does user maintain the package?)'], Response::HTTP_NOT_FOUND);
        }

        // a package found by its remote id only does not know the branch yet, a crawl will remove it
        if (null !== $movedPackageIds) {
            $deletedBranch = null;
        }

        $jobs = [];
        $skipped = [];
        $branchDeletions = [];

        /** @var Package $package */
        foreach ($packages as $package) {
            // the updater bails on a frozen package, but only after getDriver() has hit the GitHub
            // API, and a spam package with a hook can push every minute
            if ($package->isFrozen()) {
                $skipped[] = $package->getName();
                continue;
            }

            $package->setAutoUpdated($autoUpdated);

            if (null !== $deletedBranch && (!$voteOnBranchDeletion || $this->isGranted(PackageActions::DeleteVersion->value, $package))) {
                $outcome = $this->branchDeletionHandler->apply($package, $deletedBranch);
                $statsd->increment('update_pkg_api.branch_deletion', tags: ['outcome' => $outcome->value]);
                if (BranchDeletionOutcome::Deferred !== $outcome) {
                    $branchDeletions[$package->getName()] = $outcome->value;
                    continue;
                }
            }

            $moved = \in_array($package->getId(), $movedPackageIds ?? [], true);
            $job = $this->scheduler->scheduleUpdate($package, $source, updateSourceDistUrl: $moved, forceDump: $moved);
            $jobs[] = $job->getId();
        }

        $this->getEM()->flush();

        $response = ['status' => 'success', 'jobs' => $jobs, 'type' => $receiveType];
        if ($skipped) {
            $statsd->increment('update_pkg_api.skipped', tags: ['reason' => 'frozen'], value: \count($skipped));
            $response['skipped'] = $skipped;
            $response['message'] = 'Frozen packages are not updated: '.implode(', ', $skipped);
        }
        if ($branchDeletions) {
            ksort($branchDeletions);
            $response['branchDeletion'] = ['branch' => $deletedBranch, 'packages' => $branchDeletions];
        }

        return new JsonResponse($response, Response::HTTP_ACCEPTED);
    }

    /**
     * Find a user package given by its full URL
     *
     * @param value-of<self::REGEXES> $urlRegex
     *
     * @return list<Package>
     */
    protected function findPackagesByUrl(User $user, string $url, string $urlRegex): array
    {
        if (!Preg::isMatch($urlRegex, $url, $matched)) {
            return [];
        }

        if ($matched['host'] === 'packagist.org') {
            $name = Preg::replace('{^packages/}', '', (string) $matched['path']);
            $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
            if ($package !== null && $package->getMaintainers()->contains($user)) {
                return [$package];
            }
        }

        $packages = [];
        foreach ($user->getPackages() as $package) {
            if (
                $url === 'https://packagist.org/packages/'.$package->getName()
                || (
                    Preg::isMatch($urlRegex, $package->getRepository(), $candidate)
                    && strtolower($candidate['host']) === strtolower($matched['host'])
                    && strtolower($candidate['path']) === strtolower($matched['path'])
                )
            ) {
                $packages[] = $package;
            }
        }

        return $packages;
    }

    /**
     * @param User|null $user If provided it means the request came with a user's API token and not the packagist-configured secret, so we cannot be sure it is a request coming directly from github
     *
     * @return array{list<Package>, list<int>|null} the packages found, and when they were found by remote id only, the ids of those moved to the repository's new URL
     */
    protected function findGitHubPackagesByRepository(string $path, string $remoteId, ?User $user = null): array
    {
        $url = 'https://github.com/'.$path;

        $packageRepo = $this->getEM()->getRepository(Package::class);
        $packages = $packageRepo->findBy(['repository' => $url]);
        $movedPackageIds = null;

        // maybe url changed, look up by remoteId
        if (!$packages && $remoteId !== '') {
            $packages = $packageRepo->findBy(['remoteId' => $remoteId]);
            $movedPackageIds = [];

            // the remote id was provided by a user, and not by github directly, so we cannot fully trust it and should verify with github that the URL matches that id
            if (\count($packages) > 0 && $user !== null) {
                $fallbackToken = $this->fallbackGitHubAuthProvider->getAuthToken();
                if (null !== $fallbackToken) {
                    $options = ['auth_bearer' => $fallbackToken];
                } else {
                    $options = [];
                }
                $response = $this->httpClient->request('GET', 'https://api.github.com/repos/'.$path, $options);
                if ($response->getStatusCode() === 404) {
                    throw new NotFoundHttpException('Repo does not exist on github, where did this come from?!');
                }
                $data = json_decode((string) $response->getContent(), true);
                if ('github.com/'.$data['id'] !== $remoteId) {
                    throw new BadRequestHttpException('remoteId '.$remoteId.' does not match the repo URL '.$path);
                }
            }
        }

        if ($user) {
            // need to check ownership if a user is provided as we can not trust that the request came from github in this case
            $packages = array_filter($packages, static function ($p) use ($user, $packageRepo) {
                return $packageRepo->isPackageMaintainedBy($p, $user->getId());
            });
        }
        $packages = array_values($packages);

        // payloads can be replayed or user-signed, so only GitHub's current answer may move a package
        if (null !== $movedPackageIds && $packages && null !== $identity = $this->fetchGitHubRepositoryIdentity($remoteId)) {
            if ($identity->remoteId === $remoteId && null !== $identity->url && 0 === strcasecmp($identity->url, $url)) {
                foreach ($packages as $package) {
                    $movedTo = $identity->getMovedTo($package->getRepository());
                    // getMovedTo() only follows https://github.com/ URLs, older http or www ones move to the canonical URL
                    if (null === $movedTo && 'github.com' !== (RemoteRepositoryIdentity::parseUrl($package->getRepository())[0] ?? null)) {
                        $movedTo = $identity->url;
                    }
                    if (null !== $movedTo) {
                        $package->moveRepositoryTo($movedTo);
                        $movedPackageIds[] = $package->getId();
                    }
                    if ($package->getFreezeReason() === PackageFreezeReason::Gone) {
                        $package->unfreeze();
                    }
                }
            }
        }

        // a user-signed payload can carry any repository id, so only GitHub's own hook may set it (the crawler sets it otherwise)
        if (null === $user && '' !== $remoteId) {
            foreach ($packages as $package) {
                if (!$package->getRemoteId() && !$package->isRemoteRepositoryGone()) {
                    $package->setRemoteId($remoteId);
                }
            }
        }

        return [$packages, $movedPackageIds];
    }

    private function fetchGitHubRepositoryIdentity(string $remoteId): ?RemoteRepositoryIdentity
    {
        if (!Preg::isMatchStrictGroups('{^github\.com/([1-9][0-9]*)$}', $remoteId, $match)) {
            return null;
        }

        $token = $this->fallbackGitHubAuthProvider->getAuthToken();
        try {
            $response = $this->httpClient->request('GET', 'https://api.github.com/repositories/'.$match[1], null !== $token ? ['auth_bearer' => $token] : []);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $data = json_decode($response->getContent(), true);
        } catch (HttpClientExceptionInterface $e) {
            $this->logger->warning('Could not look up a GitHub repository by id', ['remoteId' => $remoteId, 'exception' => $e]);

            return null;
        }

        return \is_array($data) ? RemoteRepositoryIdentity::fromApiResponse('github.com', $data) : null;
    }
}
