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

use App\Audit\AbandonmentReason;
use App\Audit\VersionDeletionReason;
use App\Entity\Dependent;
use App\Entity\Download;
use App\Entity\FilterListEntry;
use App\Entity\FilterListEntryRepository;
use App\Entity\Job;
use App\Entity\JobRepository;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\PackageReadme;
use App\Entity\PackageRepository;
use App\Entity\PhpStat;
use App\Entity\SecurityAdvisory;
use App\Entity\SecurityAdvisoryRepository;
use App\Entity\User;
use App\Entity\Vendor;
use App\Entity\Version;
use App\Entity\VersionListItem;
use App\Entity\VersionSummary;
use App\Event\PackageAbandonedEvent;
use App\Event\PackageUnabandonedEvent;
use App\FilterList\FilterLists;
use App\Form\Model\MaintainerRequest;
use App\Form\Model\TransferPackageRequest;
use App\Form\Type\AbandonedType;
use App\Form\Type\AddMaintainerRequestType;
use App\Form\Type\PackageType;
use App\Form\Type\RemoveMaintainerRequestType;
use App\Form\Type\TransferPackageRequestType;
use App\Model\DownloadManager;
use App\Model\FavoriteManager;
use App\Model\MaintainerChangeException;
use App\Model\PackageManager;
use App\Model\ProviderManager;
use App\Package\PackageListCache;
use App\Package\VersionConstraintMatcher;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\Voter\AdminActions;
use App\Security\Voter\PackageActions;
use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\Service\GitHubUserMigrationWorker;
use App\Service\Scheduler;
use App\Support\UrlChangeRequestTracker;
use App\Util\Killswitch;
use App\Validator\PopularPackageSafety;
use Composer\MetadataMinifier\MetadataMinifier;
use Composer\Package\Version\VersionParser;
use Composer\Pcre\Preg;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\MatchNoneConstraint;
use Composer\Semver\Constraint\MultiConstraint;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\NoResultException;
use Pagerfanta\Adapter\FixedAdapter;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Predis\Client as RedisClient;
use Predis\PredisException;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Webmozart\Assert\Assert;

/**
 * @phpstan-import-type VersionArray from Version
 */
class PackageController extends Controller
{
    private const int LIST_FLUSH_EVERY = 500;
    /** ER_QUERY_TIMEOUT, what MAX_EXECUTION_TIME reports. DBAL leaves it unmapped, so it arrives as a plain DriverException. */
    private const int ER_QUERY_TIMEOUT = 3024;
    /** 50k rows deep, and only for the sorted suggesters listing: the sort cost grows with the offset, so cap it rather than spend the statement timeout on a page nobody reads. */
    private const int MAX_JSON_LISTING_PAGE = 500;
    /** Ordered listings sort the whole set per page, so they are for looking at the top of, not for walking. */
    private const int MAX_SORTED_LISTING_PAGE = 5;
    private const string STATS_RECORD_DATE = '2012-04-13 00:00:00';
    private const string RELEASES_RECORD_DATE = '2011-01-01 00:00:00';

    private const int DELETED_MALWARE_NOTICE_DAYS = 7;

    public function __construct(
        private ProviderManager $providerManager,
        private PackageListCache $listCache,
        private PackageManager $packageManager,
        private Scheduler $scheduler,
        private FavoriteManager $favoriteManager,
        private DownloadManager $downloadManager,
        private string $buildDir,
        /** @var AwsMetadata */
        private array $awsMetadata,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    #[Route(path: '/packages/', name: 'allPackages', methods: ['GET'])]
    public function allAction(): RedirectResponse
    {
        return $this->redirectToRoute('browse', [], Response::HTTP_MOVED_PERMANENTLY);
    }

    #[Route(path: '/packages/list.json', name: 'list', defaults: ['_format' => 'json'], methods: ['GET'])]
    public function listAction(
        Request $req,
        PackageRepository $repo,
        #[MapQueryParameter]
        ?string $type = null,
        #[MapQueryParameter]
        ?string $vendor = null,
    ): Response {
        $queryParams = $req->query->all();
        $fields = (array) ($queryParams['fields'] ?? []); // support single or multiple fields
        $fields = array_intersect($fields, ['repository', 'type', 'abandoned']);

        if (\count($fields) > 0) {
            $filters = array_filter([
                'type' => $type,
                'vendor' => $vendor,
            ], static fn (?string $val): bool => $val !== null);

            return $this->streamedListResponse(['packages' => self::streamPackages($repo->iteratePackagesWithFields($filters, $fields))]);
        }

        // the unfiltered listing is the one the CDN fans out to every edge, so it is served from a
        // prebuilt blob; everything below stays on the live path
        if ($type === null && $vendor === null && !$req->query->has('filter')) {
            $response = $this->cachedListResponse($req);
            if ($response !== null) {
                return $response;
            }
        }

        if ($type !== null || $vendor !== null) {
            $names = $repo->iteratePackageNamesByTypeAndVendor($type, $vendor);
        } else {
            $names = $this->providerManager->getPackageNames();
        }

        $packageFilter = null;
        if ($req->query->has('filter')) {
            $packageFilter = '{^'.str_replace('\\*', '.*?', preg_quote($req->query->getString('filter'))).'$}i';
        }

        return $this->streamedListResponse(['packageNames' => self::streamNames($names, $packageFilter)]);
    }

    /**
     * Serves the prebuilt list.json body, gzipped when the client takes it. Returns null when the
     * blob is missing or unreadable so the caller falls back to building the listing live.
     */
    private function cachedListResponse(Request $req): ?Response
    {
        $blob = $this->listCache->read();
        if ($blob === null) {
            return null;
        }

        $gzip = AcceptHeader::fromString($req->headers->get('Accept-Encoding'))->get('gzip');
        $acceptsGzip = $gzip !== null && $gzip->getQuality() > 0;

        if (!$acceptsGzip) {
            $blob = gzdecode($blob);
            if ($blob === false) {
                return null;
            }
        }

        $response = new Response($blob, Response::HTTP_OK, ['Content-Type' => 'application/json']);
        if ($acceptsGzip) {
            $response->headers->set('Content-Encoding', 'gzip');
        }
        $response->headers->set('Content-Length', (string) \strlen($blob));
        // without this the CDN could hand a gzipped body to a client that did not ask for one
        $response->setVary('Accept-Encoding');
        $response->setSharedMaxAge(300);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    /**
     * @param array<string, \Generator<array-key, mixed>> $data
     */
    private function streamedListResponse(array $data): StreamedJsonResponse
    {
        $response = new StreamedJsonResponse($data, encodingOptions: JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $response->setSharedMaxAge(300);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }

    /**
     * Yields without an explicit key on purpose: StreamedJsonResponse decides list-vs-map from the
     * first key it sees, so re-yielding the preserved keys of a filtered source would turn
     * packageNames from a JSON array into a JSON object.
     *
     * @param iterable<string>      $names
     * @param non-empty-string|null $packageFilter
     *
     * @return \Generator<int, string>
     */
    private static function streamNames(iterable $names, ?string $packageFilter): \Generator
    {
        $emitted = 0;
        foreach ($names as $name) {
            if ($packageFilter !== null && !Preg::isMatch($packageFilter, $name)) {
                continue;
            }

            yield $name;

            if (++$emitted % self::LIST_FLUSH_EVERY === 0) {
                flush();
            }
        }
    }

    /**
     * @param iterable<string, array<string, string|int|bool|null>> $packages
     *
     * @return \Generator<string, array<string, string|int|bool|null>>
     */
    private static function streamPackages(iterable $packages): \Generator
    {
        $emitted = 0;
        foreach ($packages as $name => $fields) {
            yield $name => $fields;

            if (++$emitted % self::LIST_FLUSH_EVERY === 0) {
                flush();
            }
        }
    }

    #[Route(path: '/metadata/changes.json', name: 'metadata_changes', defaults: ['_format' => 'json'], methods: ['GET'])]
    public function metadataChangesAction(Request $req, RedisClient $redis): JsonResponse
    {
        $topDump = $redis->zrevrange('metadata-dumps', 0, 0, ['WITHSCORES' => true]) ?: ['foo' => 0];
        $topDelete = $redis->zrevrange('metadata-deletes', 0, 0, ['WITHSCORES' => true]) ?: ['foo' => 0];
        // to force a resync of all clients, set metadata-oldest manually to time()*10000
        $oldestSyncPoint = (int) $redis->get('metadata-oldest') ?: 15850612240000;
        $now = max((int) current($topDump), (int) current($topDelete)) + 1;

        $since = $req->query->getInt('since');
        if (!$since || $since < 15850612240000) {
            return new JsonResponse(['error' => 'Invalid or missing "since" query parameter, make sure you store the timestamp at the initial point you started mirroring, then send that to begin receiving changes, e.g. '.$this->generateUrl('metadata_changes', ['since' => $now], UrlGeneratorInterface::ABSOLUTE_URL).' for example.', 'timestamp' => $now], Response::HTTP_BAD_REQUEST);
        }
        if ($since < $oldestSyncPoint) {
            return new JsonResponse(['actions' => [['type' => 'resync', 'time' => floor($now / 10000), 'package' => '*']], 'timestamp' => $now]);
        }

        // fetch changes from $since (inclusive) up to $now (non inclusive so -1)
        $dumps = $redis->zrangebyscore('metadata-dumps', $since, $now - 1, ['WITHSCORES' => true]);
        $deletes = $redis->zrangebyscore('metadata-deletes', $since, $now - 1, ['WITHSCORES' => true]);

        $actions = [];
        foreach ($dumps as $package => $time) {
            $actions[$package] = ['type' => 'update', 'package' => $package, 'time' => floor($time / 10000)];
        }
        foreach ($deletes as $package => $time) {
            // if a package is dumped then deleted then dumped again because it gets re-added, we want to keep the update action
            // but if it is deleted and marked as dumped within 10 seconds of the deletion, it probably was a race condition between
            // dumped job and deletion, so let's replace it by a delete job anyway
            $newestUpdate = max($actions[$package]['time'] ?? 0, $actions[$package.'~dev']['time'] ?? 0);
            if ($newestUpdate < $time / 10000 + 10) {
                $actions[$package] = ['type' => 'delete', 'package' => $package, 'time' => floor($time / 10000)];
                unset($actions[$package.'~dev']);
            }
        }

        if (\count($actions) > 100_000) {
            return new JsonResponse(['actions' => [['type' => 'resync', 'time' => floor($now / 10000), 'package' => '*']], 'timestamp' => $now]);
        }

        return new JsonResponse(['actions' => array_values($actions), 'timestamp' => $now]);
    }

    #[IsGranted(PackageActions::Create->value)]
    #[Route(path: '/packages/submit', name: 'submit')]
    public function submitPackageAction(Request $req, GitHubUserMigrationWorker $githubUserMigrationWorker, RouterInterface $router, LoggerInterface $logger, MailerInterface $mailer, string $mailFromEmail, #[CurrentUser] User $user): Response
    {
        $package = new Package();
        $package->addMaintainer($user);

        $form = $this->createSubmitForm($package, $this->generateUrl('submit'));

        $form->handleRequest($req);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                if (!$this->packageManager->create($package)) {
                    $form->get('repository')->addError(new FormError('A package with the name '.$package->getName().' already exists.'));

                    return $this->render('package/submit_package.html.twig', ['form' => $form, 'page' => 'submit']);
                }

                // a moderator may have assigned the package to someone else, and it is their token
                // that can install the hook and that later syncs reuse
                $maintainer = $package->getSubmittedOnBehalfOf() ?? $user;
                if ($maintainer->getGithubToken()) {
                    try {
                        $githubUserMigrationWorker->setupWebHook($maintainer->getGithubToken(), $package);
                    } catch (\Throwable $e) {
                        // ignore errors at this point
                    }
                }

                if ($maintainer->getId() !== $user->getId()) {
                    try {
                        $this->packageManager->notifyNewMaintainer($maintainer, $package);
                    } catch (\Throwable $e) {
                        // the package exists at this point, a failed notification must not report it as unsaved
                        $logger->error('Failed notifying '.$maintainer->getUsername().' of their new package', ['exception' => $e]);
                    }
                    $this->addFlash('success', $package->getName().' has been added to the package list and assigned to '.$maintainer->getUsername().', the repository will now be crawled.');
                } else {
                    $this->addFlash('success', $package->getName().' has been added to the package list, the repository will now be crawled.');
                }

                return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
            } catch (\Exception $e) {
                $logger->critical($e->getMessage(), ['exception' => $e]);
                $this->addFlash('error', $package->getName().' could not be saved.');
            }
        }

        return $this->render('package/submit_package.html.twig', ['form' => $form, 'page' => 'submit']);
    }

    #[IsGranted(PackageActions::Create->value)]
    #[Route(path: '/packages/fetch-info', name: 'submit.fetch_info', defaults: ['_format' => 'json'])]
    public function fetchInfoAction(Request $req, RouterInterface $router, #[CurrentUser] User $user): JsonResponse
    {
        $package = new Package();
        $package->addMaintainer($user);

        $form = $this->createSubmitForm($package);

        $form->handleRequest($req);
        if ($form->isSubmitted() && $form->isValid()) {
            $existingPackages = $this->getEM()
                ->getConnection()
                ->fetchAllAssociative(
                    'SELECT name FROM package WHERE name LIKE :query AND (frozen IS NULL OR frozen NOT IN (:suppressed))',
                    ['query' => '%/'.$package->getPackageName(), 'suppressed' => PackageFreezeReason::suppressingValues()],
                    ['suppressed' => ArrayParameterType::STRING],
                );

            $similar = [];

            foreach ($existingPackages as $existingPackage) {
                $similar[] = [
                    'name' => $existingPackage['name'],
                    'url' => $this->generateUrl('view_package', ['name' => $existingPackage['name']], UrlGeneratorInterface::ABSOLUTE_URL),
                ];
            }

            return new JsonResponse(['status' => 'success', 'name' => $package->getName(), 'similar' => $similar]);
        }

        if ($form->isSubmitted()) {
            $errors = [];
            if (\count($form->getErrors())) {
                foreach ($form->getErrors() as $error) {
                    if ($error instanceof FormError) {
                        $errors[] = $error->getMessage();
                    }
                }
            }
            foreach ($form->all() as $child) {
                if (\count($child->getErrors())) {
                    foreach ($child->getErrors() as $error) {
                        if ($error instanceof FormError) {
                            $errors[] = $error->getMessage();
                        }
                    }
                }
            }

            return new JsonResponse(['status' => 'error', 'reason' => $errors]);
        }

        return new JsonResponse(['status' => 'error', 'reason' => 'No data posted.']);
    }

    #[Route(path: '/packages/{vendor}/', name: 'view_vendor', methods: ['GET'], requirements: ['vendor' => '[A-Za-z0-9_.-]+'])]
    public function viewVendorAction(string $vendor): Response
    {
        $packages = $this->getEM()
            ->getRepository(Package::class)
            ->getFilteredQueryBuilder(['vendor' => $vendor], true)
            ->getQuery()
            ->getResult();

        if (!$packages) {
            return $this->redirectToRoute('search_web', ['q' => $vendor, 'reason' => 'vendor_not_found']);
        }

        return $this->render('package/view_vendor.html.twig', [
            'packages' => $packages,
            'meta' => $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $packages),
            'vendor' => $vendor,
            'paginate' => false,
        ]);
    }

    #[Route(path: '/p/{name}.{_format}', name: 'view_package_alias', requirements: ['name' => '[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+?)?', '_format' => '(json)'], defaults: ['_format' => 'html'], methods: ['GET'])]
    #[Route(path: '/packages/{name}', name: 'view_package_alias2', requirements: ['name' => '[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+?)?/'], defaults: ['_format' => 'html'], methods: ['GET'])]
    public function viewPackageAliasAction(Request $req, string $name): RedirectResponse
    {
        $format = $req->getRequestFormat();
        if ($format === 'html') {
            $format = null;
        }
        if ($format === 'json' || (!$format && str_ends_with($name, '.json'))) {
            throw new NotFoundHttpException('Package not found');
        }
        $name = trim($name, '/');
        // the URL generator returns an empty URL for dot segments in prod instead of throwing
        if (array_intersect(explode('/', $name), ['.', '..'])) {
            throw new NotFoundHttpException('Package not found');
        }
        if (!str_contains($name, '/')) {
            return $this->redirectToRoute('view_vendor', ['vendor' => $name, '_format' => $format]);
        }

        return $this->redirectToRoute('view_package', ['name' => $name, '_format' => $format]);
    }

    #[Route(path: '/providers/{name}.{_format}', name: 'view_providers', requirements: ['name' => '[A-Za-z0-9/_.-]+?', '_format' => '(json)'], defaults: ['_format' => 'html'], methods: ['GET'])]
    public function viewProvidersAction(Request $req, string $name, RedisClient $redis): Response
    {
        $repo = $this->getEM()->getRepository(Package::class);
        $providers = $repo->findProviders($name);
        if (!$providers) {
            if ($req->getRequestFormat() === 'json') {
                $response = new JsonResponse(['providers' => []]);
                $response->setSharedMaxAge(300);
                $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

                return $response;
            }

            return $this->redirectToRoute('search_web', ['q' => $name, 'reason' => 'package_not_found']);
        }

        if ($req->getRequestFormat() !== 'json') {
            $package = $repo->findOneBy(['name' => $name]);
            if ($package) {
                $providers[] = $package;
            }
        }

        try {
            $trendiness = [];
            foreach ($providers as $package) {
                /* @var Package $package */
                $trendiness[$package->getId()] = (int) $redis->zscore('downloads:trending', (string) $package->getId());
            }
            usort($providers, static function (Package $a, Package $b) use ($trendiness): int {
                if ($trendiness[$a->getId()] === $trendiness[$b->getId()]) {
                    return strcmp($a->getName(), $b->getName());
                }

                return $trendiness[$a->getId()] > $trendiness[$b->getId()] ? -1 : 1;
            });
        } catch (PredisException $e) {
        }

        if ($req->getRequestFormat() === 'json') {
            $meta = $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $providers);
            $response = [];
            foreach ($providers as $package) {
                $response[] = [
                    'name' => $package->getName(),
                    'description' => $package->getDescription(),
                    'type' => $package->getType(),
                    'downloads' => $meta['downloads'][$package->getId()] ?? 0,
                    'favers' => $meta['favers'][$package->getId()] ?? 0,
                ];
            }

            $response = new JsonResponse(['providers' => $response]);
            $response->setSharedMaxAge(300);
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

            return $response;
        }

        return $this->render('package/providers.html.twig', [
            'name' => $name,
            'packages' => $providers,
            'meta' => $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $providers),
            'paginate' => false,
        ]);
    }

    #[IsGranted(AdminActions::FreezePackage->value)]
    #[IsCsrfTokenValid('unfreeze', tokenKey: 'token')]
    #[Route(path: '/package/{name}/unfreeze', name: 'unfreeze_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], defaults: ['_format' => 'html'], methods: ['POST'])]
    public function unfreezePackageAction(Request $req, string $name): Response
    {
        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $this->packageManager->unfreeze($package, 'web unfreeze');

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[IsGranted(AdminActions::FreezePackage->value)]
    #[IsCsrfTokenValid('freeze', tokenKey: 'token')]
    #[Route(path: '/package/{name}/freeze', name: 'freeze_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], defaults: ['_format' => 'html'], methods: ['POST'])]
    public function freezePackageAction(Request $req, string $name, #[CurrentUser] User $user): Response
    {
        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $reason = PackageFreezeReason::tryFrom($req->request->getString('reason'));
        if ($reason === null || !\in_array($reason, PackageFreezeReason::casesForRole(true), true)) {
            $this->addFlash('error', 'Invalid freeze reason.');

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        if ($package->isFrozen()) {
            $this->addFlash('warning', 'This package is already frozen.');

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        $internalReason = trim($req->request->getString('internalReason')) ?: null;
        $this->packageManager->freeze($package, $reason, $user->getId(), $internalReason);
        $this->addFlash('success', $package->getName().' has been frozen.');

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/packages/{name}.{_format}', name: 'view_package', requirements: ['name' => Package::LENIENT_PACKAGE_NAME_REGEX, '_format' => '(json)'], defaults: ['_format' => 'html'], methods: ['GET'])]
    public function viewPackageAction(Request $req, string $name, CsrfTokenManagerInterface $csrfTokenManager, LoggerInterface $logger, AdvancedAccountProtection $advancedAccountProtection, #[CurrentUser] ?User $user = null): Response
    {
        if (!Killswitch::isEnabled(Killswitch::PAGES_ENABLED)) {
            return new Response('This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }

        if ($resp = $this->blockAbusers($req)) {
            return $resp;
        }

        if ($req->getSession()->isStarted()) {
            $req->getSession()->save();
        }

        if (Preg::isMatch('{^(?P<pkg>ext-[a-z0-9_.-]+?)/(?P<method>dependents|suggesters)$}i', $name, $match)) {
            return $this->{$match['method'].'Action'}($req, $logger, $match['pkg']);
        }

        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $this->denyAccessToSuppressedPackage($package);

        $repo = $this->getEM()->getRepository(Package::class);

        if ('json' === $req->getRequestFormat()) {
            $staticFiles = [
                $this->buildDir.'/p2/'.$package->getName().'~dev.json',
                $this->buildDir.'/p2/'.$package->getName().'.json',
            ];
            $versions = [];
            $foundFiles = false;
            $gzdecode = isset($this->awsMetadata['primary']) && $this->awsMetadata['primary'] === false;
            foreach ($staticFiles as $file) {
                if ($gzdecode) {
                    $file .= '.gz';
                }
                if (file_exists($file)) {
                    $contents = file_get_contents($file);
                    if ($contents !== false) {
                        if ($gzdecode) {
                            $contents = gzdecode($contents);
                            if ($contents === false) {
                                throw new \RuntimeException('Failed to gzdecode '.$file);
                            }
                        }
                        $contents = json_decode($contents, true);
                        if (isset($contents['packages'][$package->getName()])) {
                            $versionsData = $contents['packages'][$package->getName()];
                            if (isset($contents['minified']) && $contents['minified'] === 'composer/2.0') {
                                $versionsData = MetadataMinifier::expand($versionsData);
                            }
                            /** @var VersionArray $version */
                            foreach ($versionsData as $version) {
                                $versions[$version['version']] = $version;
                            }
                            $foundFiles = true;
                        }
                    }
                }
            }
            unset($versionsData, $contents, $staticFiles, $file);

            $data = $package->toArray($foundFiles ? $versions : $this->getEM()->getRepository(Version::class), true);

            if (Killswitch::isEnabled(Killswitch::LINKS_ENABLED)) {
                $data['dependents'] = $repo->getDependentCount($package->getName());
                $data['suggesters'] = $repo->getSuggestCount($package->getName());
            }

            try {
                if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
                    throw new \RuntimeException();
                }
                $data['downloads'] = $this->downloadManager->getDownloads($package);
                $data['favers'] = $this->favoriteManager->getFaverCount($package);
            } catch (\RuntimeException|PredisException $e) {
                $data['downloads'] = null;
                $data['favers'] = null;
            }

            if (empty($data['versions'])) {
                $data['versions'] = new \stdClass();
            }

            $response = new JsonResponse(['package' => $data]);
            if (Killswitch::isEnabled(Killswitch::LINKS_ENABLED) && Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
                $response->setSharedMaxAge(12 * 3600);
            }
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

            return $response;
        }

        $version = null;
        $expandedVersion = null;
        $versionRepo = $this->getEM()->getRepository(Version::class);
        $versions = $versionRepo->getVersionListForPackage($package);

        if (!$this->isGranted(PackageActions::ViewHiddenVersion->value, $package)) {
            $versions = array_values(array_filter($versions, static fn (VersionListItem $v): bool => $v->getDeletionReason() !== VersionDeletionReason::Hidden));
        }

        usort($versions, Package::class.'::sortVersions');

        if (\count($versions)) {
            // the default branch version is used to display the latest available source.* and homepage info
            $defaultBranch = reset($versions);
            foreach ($versions as $v) {
                if ($v->isDefaultBranch()) {
                    $defaultBranch = $v;
                    break;
                }
            }

            $expanded = $defaultBranch;
            $softDeletedFallback = null;
            foreach ($versions as $candidate) {
                if ($candidate->isDevelopment()) {
                    continue;
                }
                if ($candidate->getDeletionReason() === null) {
                    $expanded = $candidate;
                    $softDeletedFallback = null;
                    break;
                }
                if ($softDeletedFallback === null) {
                    $softDeletedFallback = $candidate;
                }
            }
            if ($softDeletedFallback !== null && $expanded === $defaultBranch) {
                $expanded = $softDeletedFallback;
            }

            // only the two versions that actually get rendered are loaded in full, the list
            // itself runs off VersionListItem to keep the JSON columns out of the page
            $fullVersionIds = [$defaultBranch->getId()];
            if ($expanded->getId() !== $defaultBranch->getId()) {
                $fullVersionIds[] = $expanded->getId();
            }
            $fullVersions = $versionRepo->findBy(['id' => $fullVersionIds]);
            $versionMap = [];
            foreach ($fullVersions as $v) {
                $versionMap[$v->getId()] = $v;
            }
            unset($fullVersions, $v, $fullVersionIds);
            $version = $versionMap[$defaultBranch->getId()];
            Assert::notNull($version);
            $expandedVersion = $versionMap[$expanded->getId()] ?? $version;
        }

        $data = [
            'package' => $package,
            'version' => $version,
            'versions' => $versions,
            'expandedVersion' => $expandedVersion,
        ];

        try {
            if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
                throw new \RuntimeException();
            }
            $data['downloads'] = $this->downloadManager->getDownloads($package);

            // The view counter exists only to spot packages that get traffic but no installs, so
            // it is only worth a Redis write while that can still be concluded. Downloads and
            // createdAt never move back below these thresholds, and suspect is never unset here,
            // so a package that fails this check can never need the counter again.
            if (
                !$package->isSuspect()
                && $data['downloads']['total'] <= PackageRepository::SUSPECT_VIEWS_MAX_DOWNLOADS
                && $package->getCreatedAt()->getTimestamp() >= strtotime(PackageRepository::SUSPECT_VIEWS_MIN_CREATED_AT)
                && $this->downloadManager->incrementViews($package) >= 100
            ) {
                $vendorRepo = $this->getEM()->getRepository(Vendor::class);
                if (!$vendorRepo->isVerified($package->getVendor())) {
                    $package->setSuspect('Too many views');
                    $repo->markPackageSuspect($package);
                }

                // The counter has served its purpose either way, so drop it: a package we just
                // marked suspect stops counting above, and for a verified vendor nothing can ever
                // come of it. Restarting from zero also spaces the isVerified() lookup back out to
                // once per 100 views instead of once per view from here on.
                $this->downloadManager->deleteViews($package->getId());
            }

            if ($user) {
                $data['is_favorite'] = $this->favoriteManager->isMarked($user, $package);
            }
        } catch (\RuntimeException|PredisException) {
        }

        $data['dependents'] = Killswitch::isEnabled(Killswitch::PAGE_DETAILS_ENABLED) && Killswitch::isEnabled(Killswitch::LINKS_ENABLED) ? $repo->getDependentCount($package->getName()) : 0;
        $data['suggesters'] = Killswitch::isEnabled(Killswitch::PAGE_DETAILS_ENABLED) && Killswitch::isEnabled(Killswitch::LINKS_ENABLED) ? $repo->getSuggestCount($package->getName()) : 0;

        // Invited users can accept or decline their invitation on the package page.
        // Maintainers and admins can see and cancel all open invitations there.
        if ($user !== null) {
            $invitationRepo = $this->getEM()->getRepository(MaintainerInvitation::class);
            if (!$package->isMaintainer($user)) {
                $invitation = $invitationRepo->findOneByPackageAndUser($package, $user);
                $data['viewerInvitation'] = $invitation?->isAcceptable() ? $invitation : null;
            }
            $data['openMaintainerInvitations'] = $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::RemoveMaintainer, $package)
                ? $invitationRepo->findActiveByPackage($package) : [];
        }

        if (Killswitch::isEnabled(Killswitch::PAGE_DETAILS_ENABLED)) {
            $securityAdvisoryRepository = $this->getEM()->getRepository(SecurityAdvisory::class);
            $securityAdvisories = $securityAdvisoryRepository->getPackageSecurityAdvisories($package->getName());
            $data['securityAdvisories'] = \count($securityAdvisories);
            $data['hasVersionSecurityAdvisories'] = [];
            $versionParser = new VersionParser();
            $affectedVersionsConstraint = new MatchNoneConstraint();
            foreach ($securityAdvisories as $advisory) {
                try {
                    $advisoryConstraint = $versionParser->parseConstraints($advisory['affectedVersions']);
                    $affectedVersionsConstraint = MultiConstraint::create([$affectedVersionsConstraint, $advisoryConstraint], false);
                } catch (\UnexpectedValueException) {
                    // ignore parsing errors, advisory must be invalid
                }
            }

            foreach ($versions as $version) {
                if ($affectedVersionsConstraint->matches(new Constraint('=', $version->getNormalizedVersion()))) {
                    $data['hasVersionSecurityAdvisories'][$version->getId()] = true;
                }
            }

            $data['listsFlaggingVersionsAsMalware'] = [];
            $data['listsFlaggingDeletedVersionsAsMalware'] = [];
            $data['showDeletedMalwareNotice'] = false;
            $data['deletedMalwareNoticeExpiresAt'] = null;
            $data['hasVersionsFlaggedAsMalware'] = [];
            $lastFlaggedVersionDeletedAt = null;
            $packageVersionsFlaggedAsMalware = $this->getEM()->getRepository(FilterListEntry::class)->getPackageVersionsFlaggedAsMalwareForPackage($package);
            foreach ($packageVersionsFlaggedAsMalware as $packageVersionFlaggedAsMalware) {
                $constraint = $versionParser->parseConstraints($packageVersionFlaggedAsMalware->getVersion());
                $source = $packageVersionFlaggedAsMalware->getSource();
                foreach ($versions as $version) {
                    if ($constraint->matches(new Constraint('=', $version->getNormalizedVersion()))) {
                        $data['hasVersionsFlaggedAsMalware'][$version->getId()] = true;
                        $deletedAt = $version->getSoftDeletedAt();
                        if (null === $deletedAt) {
                            $data['listsFlaggingVersionsAsMalware'][$source->value] = $source;
                        } else {
                            $data['listsFlaggingDeletedVersionsAsMalware'][$source->value] = $source;
                            if (null === $lastFlaggedVersionDeletedAt || $deletedAt > $lastFlaggedVersionDeletedAt) {
                                $lastFlaggedVersionDeletedAt = $deletedAt;
                            }
                        }
                    }
                }
            }
            // Any deletion counts, including tags removed upstream by whoever controls the repo,
            // so keep a softer notice up for a while rather than clearing the warning instantly.
            if (!$data['listsFlaggingVersionsAsMalware'] && null !== $lastFlaggedVersionDeletedAt) {
                $latestStable = array_find($versions, static fn (VersionListItem $v): bool => 'stable' === VersionParser::parseStability($v->getNormalizedVersion()));
                $expiresAt = $lastFlaggedVersionDeletedAt->modify('+'.self::DELETED_MALWARE_NOTICE_DAYS.' days');
                // without a newer stable release the deleted malware is still the latest one people saw, so the notice does not expire
                if (null !== $latestStable && isset($data['hasVersionsFlaggedAsMalware'][$latestStable->getId()])) {
                    $data['showDeletedMalwareNotice'] = true;
                } elseif ($expiresAt > new \DateTimeImmutable()) {
                    $data['showDeletedMalwareNotice'] = true;
                    $data['deletedMalwareNoticeExpiresAt'] = $expiresAt;
                }
            }

            // The template renders each of these behind the matching voter grant, and building them
            // is not free - createView() on the remove-maintainer form materialises an EntityType
            // choice list with a DB query - so visitors who cannot see a form must not pay for it.
            $maintainerCount = $package->getMaintainers()->count();
            $data['addMaintainerForm'] = $maintainerCount + \count($data['openMaintainerInvitations'] ?? []) < Package::MAX_MAINTAINERS && $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::AddMaintainer, $package)
                ? $this->createAddMaintainerForm($package)->createView() : null;
            // Admins can remove the last maintainer, so no maintainer has to stay.
            $minimumMaintainers = $this->isGranted('ROLE_EDIT_PACKAGES') ? 0 : 1;
            $canRemoveMaintainer = $maintainerCount > $minimumMaintainers && $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::RemoveMaintainer, $package);
            $data['removeMaintainerForm'] = $canRemoveMaintainer ? $this->createRemoveMaintainerForm($package)->createView() : null;
            $data['transferPackageForm'] = $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::TransferPackage, $package)
                ? $this->createTransferPackageForm($package)->createView() : null;
            $data['deleteForm'] = $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::Delete, $package)
                ? $this->createDeletePackageForm($package)->createView() : null;
            // maintainers past the download limit still get a Delete entry, which explains the support route
            $data['deleteBlocked'] = $data['deleteForm'] === null && $user !== null && $package->isMaintainer($user);
        } else {
            $data['hasVersionSecurityAdvisories'] = [];
            $data['hasVersionsFlaggedAsMalware'] = [];
            $data['listsFlaggingVersionsAsMalware'] = [];
            $data['listsFlaggingDeletedVersionsAsMalware'] = [];
            $data['showDeletedMalwareNotice'] = false;
            $data['deletedMalwareNoticeExpiresAt'] = null;
        }

        // A single CSRF token covers every version-mutation action on this package. The actions
        // (delete, recover, admin-delete, hide) are gated independently by voter grants on the
        // template side; collapsing the token to one value avoids generating and shipping four
        // separate tokens to the page.
        $data['canDeleteVersion'] = $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::DeleteVersion, $package);
        // The admin-delete reason prompt is only meaningful when the actor is not a maintainer of
        // this package — for admin-maintainers, the basic delete flow already attributes the action
        // to them as a maintainer.
        $data['canAdminDeleteVersion'] = !$package->isMaintainer($user) && $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::AdminDeleteVersion, $package);
        $data['canHideVersion'] = $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::HideVersion, $package);
        if ($data['canDeleteVersion'] || $data['canAdminDeleteVersion'] || $data['canHideVersion']) {
            $data['manageVersionsCsrfToken'] = $csrfTokenManager->getToken('manage_versions');
        }
        if ($this->isGranted(PackageActions::Update->value, $package)) {
            $lastJob = $this->getEM()->getRepository(Job::class)->findLatestExecutedJob($package->getId(), 'package:updates');
            $data['lastJobWarning'] = null;
            $data['lastJobStatus'] = $lastJob?->getStatus();
            $data['lastJobMsg'] = $lastJob ? $lastJob->getResult()['message'] ?? '' : null;
            $data['lastJobDetails'] = $lastJob ? $lastJob->getResult()['details'] ?? '' : null;
            if ($lastJob) {
                switch ($lastJob->getStatus()) {
                    case Job::STATUS_COMPLETED:
                        if (str_contains((string) $data['lastJobDetails'], 'does not match version')) {
                            $data['lastJobWarning'] = 'Some tags were ignored because of a version mismatch in composer.json, <a href="https://blog.packagist.com/tagged-a-new-release-for-composer-and-it-wont-show-up-on-packagist/">read more</a>.';
                        }
                        break;
                    case Job::STATUS_FAILED:
                        $data['lastJobWarning'] = 'The last update failed, see the log for more infos.';
                        break;
                    case Job::STATUS_ERRORED:
                        $data['lastJobWarning'] = 'The last update failed in an unexpected way.';
                        break;
                }
            }
        }

        if ($this->isGranted('ROLE_DISABLE_PACKAGES')) {
            $data['markSafeCsrfToken'] = $csrfTokenManager->getToken('mark_safe');
            $data['freezeCsrfToken'] = $csrfTokenManager->getToken('freeze');
            $data['unfreezeCsrfToken'] = $csrfTokenManager->getToken('unfreeze');
        }

        $data['readme'] = $this->getEM()->find(PackageReadme::class, $package->getId());

        return $this->render('package/view_package.html.twig', $data);
    }

    #[Route(path: '/packages/{name}/downloads.{_format}', name: 'package_downloads_full', requirements: ['name' => Package::PACKAGE_NAME_REGEX, '_format' => '(json)'], methods: ['GET'])]
    public function viewPackageDownloadsAction(Request $req, string $name): Response
    {
        if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
            return new Response('This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }

        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }
        $this->denyAccessToSuppressedPackage($package);

        $versions = $this->getEM()->getRepository(Version::class)->getVersionListForPackage($package);
        $data = [
            'name' => $package->getName(),
        ];

        try {
            $data['downloads']['total'] = $this->downloadManager->getDownloads($package);
            $data['favers'] = $this->favoriteManager->getFaverCount($package);
        } catch (PredisException) {
            $data['downloads']['total'] = null;
            $data['favers'] = null;
        }

        foreach ($versions as $version) {
            try {
                $data['downloads']['versions'][$version->getVersion()] = $this->downloadManager->getDownloads($package, $version->getId());
            } catch (PredisException) {
                $data['downloads']['versions'][$version->getVersion()] = null;
            }
        }

        $response = new JsonResponse(['package' => $data], Response::HTTP_OK);
        if (!self::isSuppressed($package)) {
            $response->setSharedMaxAge(3600);
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $response;
    }

    #[Route(path: '/versions/{versionId}.{_format}', name: 'view_version', requirements: ['versionId' => Requirement::DIGITS, '_format' => '(json)'], methods: ['GET'])]
    public function viewPackageVersionAction(Request $req, int $versionId): JsonResponse
    {
        if ($req->getSession()->isStarted()) {
            $req->getSession()->save();
        }

        $repo = $this->getEM()->getRepository(Version::class);

        try {
            $version = $repo->getFullVersion($versionId);
        } catch (NoResultException) {
            return new JsonResponse(['status' => 'error', 'message' => 'The version could not be found, it may have been deleted in the meantime? Try reloading the page.'], Response::HTTP_NOT_FOUND);
        }

        if (
            !$this->canViewPackage($version->getPackage())
            || ($version->getDeletionReason() === VersionDeletionReason::Hidden && !$this->isGranted(PackageActions::ViewHiddenVersion->value, $version->getPackage()))
        ) {
            return new JsonResponse(['status' => 'error', 'message' => 'The version could not be found, it may have been deleted in the meantime? Try reloading the page.'], Response::HTTP_NOT_FOUND);
        }

        $resp = new JsonResponse([
            'content' => $this->renderView(
                'package/version_details.html.twig',
                ['version' => $version]
            ),
        ]);

        // Soft-deleted versions cannot be cached as they render details based on logged in user.
        if (!$version->isDevelopment() && !$version->isSoftDeleted() && !self::isSuppressed($version->getPackage())) {
            $resp->setSharedMaxAge(24 * 3600);
            $resp->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $resp;
    }

    #[Route(path: '/packages/{name}/versions.json', name: 'view_package_versions_matching', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['GET'])]
    public function viewPackageVersionsMatchingAction(Request $req, string $name, VersionConstraintMatcher $matcher): JsonResponse
    {
        if ($req->getSession()->isStarted()) {
            $req->getSession()->save();
        }

        $constraint = trim($req->query->getString('constraint'));
        if ($constraint === '' || \strlen($constraint) > 200) {
            return new JsonResponse(['status' => 'error', 'message' => 'Provide a version constraint of at most 200 characters.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $package = $this->getEM()->getRepository(Package::class)->getPackageByName($name);
        } catch (NoResultException) {
            return new JsonResponse(['status' => 'error', 'message' => 'Package not found'], Response::HTTP_NOT_FOUND);
        }
        if (!$this->canViewPackage($package)) {
            return new JsonResponse(['status' => 'error', 'message' => 'Package not found'], Response::HTTP_NOT_FOUND);
        }

        $versions = $this->getEM()->getRepository(Version::class)->getVersionListForPackage($package);
        $canViewHidden = $this->isGranted(PackageActions::ViewHiddenVersion->value, $package);
        if (!$canViewHidden) {
            $versions = array_filter($versions, static fn (VersionListItem $v): bool => $v->getDeletionReason() !== VersionDeletionReason::Hidden);
        }

        try {
            $matches = $matcher->filter($versions, $constraint);
        } catch (\UnexpectedValueException $e) {
            return new JsonResponse(['status' => 'error', 'message' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
        usort($matches, Package::class.'::sortVersions');

        $resp = new JsonResponse([
            'constraint' => $constraint,
            'versions' => array_map(static fn (VersionListItem $v): string => $v->getVersion(), $matches),
        ]);
        // hidden versions would leak through a shared cache, and users who see them get their own
        // URL (hidden=1) so a cached response without them is never served to them
        if (!$canViewHidden && !$req->query->has('hidden') && !self::isSuppressed($package)) {
            $resp->setSharedMaxAge(300);
            $resp->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $resp;
    }

    #[IsCsrfTokenValid('manage_versions')]
    #[Route(path: '/versions/{versionId}', name: 'delete_version', requirements: ['versionId' => Requirement::DIGITS], methods: ['DELETE'])]
    public function deletePackageVersionAction(int $versionId, #[CurrentUser] User $user): Response
    {
        $repo = $this->getEM()->getRepository(Version::class);

        try {
            $version = $repo->getFullVersion($versionId);
        } catch (NoResultException) {
            return new Response('Version '.$versionId.' not found', Response::HTTP_NOT_FOUND);
        }
        $package = $version->getPackage();

        $this->denyAccessUnlessGranted(PackageActions::DeleteVersion->value, $package, 'No permission to delete versions');

        // Dev branches track a moving target; allow permanent deletion.
        // Stable versions are immutable snapshots and are only soft-deleted here, so they can be
        // recovered later by the maintainer or surfaced to administrators if needed.
        $softDeleted = !$version->isDevelopment();
        $deletionTitle = null;
        if ($softDeleted) {
            // An admin who also maintains the package is acting on their own package — record it as
            // a maintainer deletion. The dedicated admin-delete route is the explicit signal for
            // "use admin powers here."
            $reason = !$package->isMaintainer($user) && $this->isGranted(PackageActions::AdminDeleteVersion->value, $package)
                ? VersionDeletionReason::DeletedByAdmin
                : VersionDeletionReason::DeletedByMaintainer;
            $repo->softDelete($version, $reason, null, null, $user);
            $deletionTitle = $reason === VersionDeletionReason::DeletedByAdmin
                ? 'Removed by admin on '.gmdate('Y-m-d H:i:s').' UTC'
                : 'Deleted by maintainer on '.gmdate('Y-m-d H:i:s').' UTC';
        } else {
            $repo->remove($version);
        }

        $this->getEM()->flush();

        return new JsonResponse(['softDeleted' => $softDeleted, 'deletionTitle' => $deletionTitle]);
    }

    #[IsCsrfTokenValid('manage_versions')]
    #[Route(path: '/versions/{versionId}/admin-delete', name: 'admin_delete_version', requirements: ['versionId' => Requirement::DIGITS], methods: ['POST'])]
    public function adminSoftDeleteVersionAction(Request $req, int $versionId, #[CurrentUser] User $user): Response
    {
        $repo = $this->getEM()->getRepository(Version::class);
        try {
            $version = $repo->getFullVersion($versionId);
        } catch (NoResultException) {
            return new Response('Version '.$versionId.' not found', Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted(PackageActions::AdminDeleteVersion->value, $version->getPackage(), 'No permission to admin-delete versions');

        $reasonText = trim($req->request->getString('reason')) ?: null;
        $internalReasonText = trim($req->request->getString('internalReason')) ?: null;

        $repo->softDelete($version, VersionDeletionReason::DeletedByAdmin, $reasonText, $internalReasonText, $user);
        $this->getEM()->flush();

        // deletionTitle becomes a public tooltip, so it only carries the public reason.
        $deletionTitle = 'Removed by admin on '.gmdate('Y-m-d H:i:s').' UTC'
            .($reasonText !== null ? ': '.$reasonText : '');

        return new JsonResponse(['softDeleted' => true, 'deletionTitle' => $deletionTitle]);
    }

    #[IsCsrfTokenValid('manage_versions')]
    #[Route(path: '/versions/{versionId}/admin-hide', name: 'admin_hide_version', requirements: ['versionId' => Requirement::DIGITS], methods: ['POST'])]
    public function adminHideVersionAction(Request $req, int $versionId, #[CurrentUser] User $user): Response
    {
        $repo = $this->getEM()->getRepository(Version::class);
        try {
            $version = $repo->getFullVersion($versionId);
        } catch (NoResultException) {
            return new Response('Version '.$versionId.' not found', Response::HTTP_NOT_FOUND);
        }

        $this->denyAccessUnlessGranted(PackageActions::HideVersion->value, $version->getPackage(), 'No permission to hide versions');

        // Admins may hide a version that is already soft-deleted as gone-from-upstream or
        // maintainer-pulled, without recovering it first. Admin-pulled rows already carry a
        // deliberate admin decision and Hidden rows are already hidden, so those go through recover.
        $currentReason = $version->getDeletionReason() ?? VersionDeletionReason::AutoDeletedMissing;
        if ($version->isSoftDeleted() && !$currentReason->isHideableByAdmin()) {
            throw new AccessDeniedException('This version must be recovered before it can be hidden.');
        }

        $reasonText = trim($req->request->getString('reason')) ?: null;
        $internalReasonText = trim($req->request->getString('internalReason')) ?: null;

        $repo->softDelete($version, VersionDeletionReason::Hidden, $reasonText, $internalReasonText, $user);
        $this->getEM()->flush();

        // Read off the entity so the ajax tooltip matches what a page reload renders.
        $deletionTitle = $version->getDeletionTitle();

        return new JsonResponse(['softDeleted' => true, 'deletionTitle' => $deletionTitle, 'deletionIcon' => 'bi-eye-slash-fill']);
    }

    #[IsCsrfTokenValid('manage_versions')]
    #[Route(path: '/versions/{versionId}/recover', name: 'recover_version', requirements: ['versionId' => Requirement::DIGITS], methods: ['POST'])]
    public function recoverPackageVersionAction(int $versionId, #[CurrentUser] User $user): Response
    {
        $repo = $this->getEM()->getRepository(Version::class);
        try {
            $version = $repo->getFullVersion($versionId);
        } catch (NoResultException) {
            return new Response('Version '.$versionId.' not found', Response::HTTP_NOT_FOUND);
        }
        $package = $version->getPackage();

        $this->denyAccessUnlessGranted(PackageActions::RecoverVersion->value, $package, 'No permission to recover versions');

        // Per-reason recovery: admins can recover anything; maintainers can only recover what they
        // (or the auto-missing flow) created. AdminDeleted rows stay locked unless an admin acts.
        $reason = $version->getDeletionReason();
        if ($reason !== null && !$reason->isRecoverableByMaintainer() && !$this->isGranted(PackageActions::AdminDeleteVersion->value, $package)) {
            throw new AccessDeniedException('This version was removed by an administrator and cannot be recovered here.');
        }

        $repo->recover($version, $user);
        $this->getEM()->flush();

        return new Response('', Response::HTTP_NO_CONTENT);
    }

    #[Route(path: '/packages/{name}', name: 'update_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], defaults: ['_format' => 'json'], methods: ['PUT'])]
    public function updatePackageAction(Request $req, string $name, #[CurrentUser] User $user): Response
    {
        try {
            $package = $this->getEM()
                ->getRepository(Package::class)
                ->getPackageByName($name);
        } catch (NoResultException) {
            return new JsonResponse(['status' => 'error', 'message' => 'Package not found'], Response::HTTP_NOT_FOUND);
        }

        if ($package->isFrozen() && $package->getFreezeReason()?->suppressesPackage()) {
            throw new NotFoundHttpException('This package has been frozen');
        }

        $update = $req->request->getBoolean('update', $req->query->getBoolean('update'));
        $autoUpdated = $req->request->get('autoUpdated', $req->query->get('autoUpdated'));
        $updateSourceDistUrl = $req->request->getBoolean('updateAll', $req->query->getBoolean('updateAll'));
        $manualUpdate = $req->request->getBoolean('manualUpdate', $req->query->getBoolean('manualUpdate'));

        // check that a user is logged in to trigger an update on a package they don't own at least to avoid abuse
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['status' => 'error', 'message' => 'Invalid credentials'], Response::HTTP_FORBIDDEN);
        }

        $canUpdatePackage = $this->isGranted(PackageActions::Update->value, $package);
        if ($canUpdatePackage || !$package->wasUpdatedInTheLast24Hours()) {
            // do not let non-maintainers execute update with those flags
            if (!$canUpdatePackage) {
                $autoUpdated = null;
                $updateSourceDistUrl = false;
                $manualUpdate = false;
            }

            if (null !== $autoUpdated) {
                $package->setAutoUpdated(filter_var($autoUpdated, \FILTER_VALIDATE_BOOLEAN) ? Package::AUTO_MANUAL_HOOK : 0);
                $this->getEM()->flush();
            }

            if ($update) {
                $job = $this->scheduler->scheduleUpdate($package, 'button/api', $updateSourceDistUrl, false, null, $manualUpdate);

                return new JsonResponse(['status' => 'success', 'job' => $job->getId()], Response::HTTP_ACCEPTED);
            }

            return new JsonResponse(['status' => 'success'], Response::HTTP_ACCEPTED);
        }

        return new JsonResponse(['status' => 'error', 'message' => 'Package was already updated in the last 24 hours'], Response::HTTP_NOT_FOUND);
    }

    #[Route(path: '/packages/{name}', name: 'delete_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['DELETE'])]
    public function deletePackageAction(Request $req, string $name): Response
    {
        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $this->denyAccessUnlessGranted(PackageActions::Delete->value, $package);

        // Optional deletion reasons, only recorded for admins
        $reason = $internalReason = null;
        if ($this->isGranted('ROLE_DELETE_PACKAGES')) {
            $reason = trim($req->request->getString('reason')) ?: null;
            $internalReason = trim($req->request->getString('internalReason')) ?: null;
        }

        $form = $this->createDeletePackageForm($package);
        $form->submit($req->request->all('form'));
        if ($form->isSubmitted() && $form->isValid()) {
            if ($req->getSession()->isStarted()) {
                $req->getSession()->save();
            }

            $this->packageManager->deletePackage($package, $reason, $internalReason);

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return new Response('Invalid form input', Response::HTTP_BAD_REQUEST);
    }

    #[Route(path: '/packages/{name:package}/delete', name: 'delete_package_blocked', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['GET'])]
    public function deletePackageBlockedAction(#[MapEntity] Package $package, AdvancedAccountProtection $advancedAccountProtection, #[CurrentUser] User $user): Response
    {
        if (!$package->isMaintainer($user)) {
            throw $this->createAccessDeniedException();
        }

        // the page below is about popular packages, suppressed ones get the package page's 404 instead
        if ($package->getFreezeReason()?->suppressesPackage() || $advancedAccountProtection->isGrantedOrConfirmable(PackageActions::Delete, $package)) {
            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        return $this->render('package/delete_blocked.html.twig', ['package' => $package], new Response(status: Response::HTTP_FORBIDDEN));
    }

    #[Route(path: '/packages/{name:package}/maintainers/', name: 'add_maintainer', requirements: ['name' => Package::PACKAGE_NAME_REGEX])]
    public function createMaintainerAction(Request $req, #[MapEntity] Package $package, #[CurrentUser] User $user, LoggerInterface $logger): RedirectResponse
    {
        $this->denyAccessUnlessGranted(PackageActions::AddMaintainer->value, $package);

        $form = $this->createAddMaintainerForm($package);
        $form->handleRequest($req);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $em = $this->getEM();
                if ($username = $form->getData()->getUser()) {
                    $maintainer = $em->getRepository(User::class)->findOneByUsernameOrEmail($username);
                }

                if (!empty($maintainer) && $maintainer->isAccountActive()) {
                    if ($package->isMaintainer($maintainer)) {
                        $this->addFlash('success', $maintainer->getUsername().' is already a '.$package->getName().' maintainer.');
                    } elseif ($invitation = $this->packageManager->inviteMaintainer($package, $maintainer, $user)) {
                        try {
                            $em->flush();
                        } catch (UniqueConstraintViolationException) {
                            // A concurrent request created the invitation for the same user first.
                            $this->addFlash('success', $maintainer->getUsername().' has already been invited to maintain '.$package->getName().'.');

                            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
                        }
                        $this->packageManager->sendMaintainerInvitationEmail($invitation);

                        $this->addFlash('success', $maintainer->getUsername().' has been invited to maintain '.$package->getName().' and becomes a maintainer after accepting the invitation.');
                    } else {
                        $this->addFlash('success', $maintainer->getUsername().' has already been invited to maintain '.$package->getName().'.');
                    }

                    return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
                }
                $this->addFlash('error', 'The user could not be found.');
            } catch (MaintainerChangeException $e) {
                $this->addFlash('error', $e->getMessage().'.');
            } catch (\Exception $e) {
                $logger->critical($e->getMessage(), ['exception' => $e]);
                $this->addFlash('error', 'The maintainer could not be added.');
            }
        }

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/packages/{name:package}/maintainers/delete', name: 'remove_maintainer', requirements: ['name' => Package::PACKAGE_NAME_REGEX])]
    public function removeMaintainerAction(Request $req, #[MapEntity] Package $package, #[CurrentUser] User $user, LoggerInterface $logger): Response
    {
        $this->denyAccessUnlessGranted(PackageActions::RemoveMaintainer->value, $package);

        $removeMaintainerForm = $this->createRemoveMaintainerForm($package);
        $removeMaintainerForm->handleRequest($req);
        if ($removeMaintainerForm->isSubmitted() && $removeMaintainerForm->isValid()) {
            try {
                $em = $this->getEM();
                if ($username = $removeMaintainerForm->getData()->getUser()) {
                    $maintainer = $em->getRepository(User::class)->findOneByUsernameOrEmail($username);
                }

                if (!empty($maintainer)) {
                    if ($this->packageManager->removeMaintainer($package, $maintainer, $user, allowLastMaintainer: $this->isGranted('ROLE_EDIT_PACKAGES'))) {
                        $em->flush();
                        $this->addFlash('success', $maintainer->getUsername().' is no longer a '.$package->getName().' maintainer.');
                        if ($package->getMaintainers()->isEmpty()) {
                            $this->addFlash('warning', $package->getName().' has no maintainers now. Use Transfer Ownership to invite a new maintainer.');
                        }
                    } else {
                        $this->addFlash('error', $maintainer->getUsername().' is not a '.$package->getName().' maintainer.');
                    }

                    return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
                }
                $this->addFlash('error', 'The user could not be found.');
            } catch (MaintainerChangeException $e) {
                $this->addFlash('error', $e->getMessage().'.');
            } catch (\Exception $e) {
                $logger->critical($e->getMessage(), ['exception' => $e]);
                $this->addFlash('error', 'The maintainer could not be removed.');
            }
        }

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/packages/{name:package}/transfer/', name: 'transfer_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['GET', 'POST'])]
    public function transferPackageAction(Request $req, #[MapEntity] Package $package, #[CurrentUser] User $user, LoggerInterface $logger): RedirectResponse
    {
        $this->denyAccessUnlessGranted(PackageActions::TransferPackage->value, $package);

        $form = $this->createTransferPackageForm($package);
        $form->handleRequest($req);

        if (!$form->isSubmitted()) {
            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        if (!$form->isValid()) {
            foreach ($form->getErrors(true, true) as $error) {
                $this->addFlash('error', $error->getMessage());
            }

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        try {
            $newMaintainers = $form->getData()->maintainers->toArray();
            $removeCurrentMaintainersNow = $form->getData()->removeCurrentMaintainersNow && $this->isGranted('ROLE_EDIT_PACKAGES');

            $result = $this->packageManager->transferPackageByInvitation($user, $package, $newMaintainers, $removeCurrentMaintainersNow);
            $this->getEM()->flush();
            foreach ($result['invitations'] as $invitation) {
                $this->packageManager->sendMaintainerInvitationEmail($invitation);
            }

            $this->addTransferFlashes($package, $result);

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        } catch (MaintainerChangeException $e) {
            $this->addFlash('error', $e->getMessage().'.');
        } catch (\Exception $e) {
            $logger->critical($e->getMessage(), ['exception' => $e]);
            $this->addFlash('error', 'The package could not be transferred.');
        }

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    /**
     * @param array{removed: list<User>, invited: list<User>, invitations: list<MaintainerInvitation>, cancelled: list<User>, removalPending: list<User>} $result
     */
    private function addTransferFlashes(Package $package, array $result): void
    {
        $messages = [
            'removed' => 'Removed maintainers: %s',
            'invited' => 'Invited maintainers: %s. They become maintainers after accepting the invitation',
            'cancelled' => 'Cancelled invitations: %s',
            'removalPending' => '%s will be removed when the first invited maintainer accepts',
        ];
        foreach ($messages as $key => $message) {
            if ($result[$key]) {
                $usernames = array_map(static fn (User $user) => $user->getUsername(), $result[$key]);
                $this->addFlash('success', \sprintf($message, implode(', ', $usernames)));
            }
        }

        if ($package->getMaintainers()->isEmpty()) {
            $this->addFlash('warning', 'The package has no maintainers until an invited user accepts');
        }
        if (!array_filter($result)) {
            $this->addFlash('warning', 'Package maintainers are identical and have not been changed');
        }
    }

    #[Route(path: '/packages/{name:package}/edit', name: 'edit_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX])]
    public function editAction(Request $req, #[MapEntity] Package $package, UrlChangeRequestTracker $urlChangeTracker, #[CurrentUser] ?User $user = null): Response
    {
        $this->denyAccessUnlessGranted(PackageActions::Edit->value, $package);

        // Only for support admins: from a link, the prefill and the reference would let anyone dress
        // up a hijack URL as an official request to a maintainer.
        $isSupportAdmin = $this->isGranted('ROLE_EDIT_PACKAGES');
        $fromSupport = $isSupportAdmin && $req->isMethod('GET');

        // Never via setRepository(): it probes the URL, so a GET would reach a host the requester chose.
        $prefill = $fromSupport ? trim($req->query->getString('repository')) : '';
        if (mb_strlen($prefill) > 255) {
            $prefill = '';
        }
        $previousUrl = $package->getRepository();

        $builder = $this->createFormBuilder($package, ['validation_groups' => ['Update']])
            ->add('repository', TextType::class, $prefill !== '' ? ['data' => $prefill] : []);
        if ($isSupportAdmin) {
            // Unmapped and hidden so the reference survives the POST: the form's action is generated
            // without a query string, so reading it back off the URL would only ever work on the GET.
            $builder->add('supportRequest', HiddenType::class, [
                'mapped' => false,
                'data' => $fromSupport ? $req->query->getString('supportRequest') : '',
            ]);
        }
        $form = $builder
            ->setMethod('POST')
            ->setAction($this->generateUrl('edit_package', ['name' => $package->getName()]))
            ->getForm();

        $form->handleRequest($req);
        $supportRequestId = $form->has('supportRequest') && \is_string($id = $form->get('supportRequest')->getData()) ? $id : '';
        if ($form->isSubmitted() && $form->isValid()) {
            // Force updating of packages once the package is viewed after the redirect.
            $package->setCrawledAt(null);

            $em = $this->getEM();
            $em->persist($package);
            $em->flush();

            $urlChangeTracker->noteAppliedChange($package, $previousUrl, $supportRequestId, $user);

            $this->addFlash('success', 'Changes saved.');

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        return $this->render('package/edit.html.twig', [
            'package' => $package,
            'form' => $form,
            // Set only when the popularity guard is what rejected the edit, so the support workflow
            // is offered exactly where it is the answer.
            'urlChangeBlocked' => $this->popularityBlockedUrl($form),
            'prefilled' => $prefill !== '',
            'supportRequestId' => $supportRequestId,
        ]);
    }

    /**
     * The URL the popularity guard rejected. UNKNOWN_POPULARITY_ERROR is excluded: during a Redis
     * outage every package looks popular, and they should not all be sent to the support queue.
     *
     * @param FormInterface<Package> $form
     */
    private function popularityBlockedUrl(FormInterface $form): ?string
    {
        foreach ($form->getErrors(true) as $error) {
            $cause = $error->getCause();
            if ($cause instanceof ConstraintViolation && $cause->getCode() === PopularPackageSafety::POPULAR_PACKAGE_ERROR) {
                $data = $form->get('repository')->getViewData();

                return \is_string($data) && $data !== '' ? $data : null;
            }
        }

        return null;
    }

    #[Route(path: '/packages/{name:package}/abandon', name: 'abandon_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX])]
    public function abandonAction(Request $request, #[MapEntity] Package $package, #[CurrentUser] ?User $user = null): Response
    {
        $this->denyAccessUnlessGranted(PackageActions::Abandon->value, $package);

        $form = $this->createForm(AbandonedType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $package->setAbandoned(true);
            $package->setReplacementPackage(str_replace('https://packagist.org/packages/', '', (string) $form->get('replacement')->getData()));
            $this->eventDispatcher->dispatch(new PackageAbandonedEvent($package, AbandonmentReason::Manual));

            $package->setIndexedAt(null);
            $package->setCrawledAt(new \DateTimeImmutable());
            $package->setUpdatedAt(new \DateTimeImmutable());
            $package->markForDump();

            $em = $this->getEM();
            $em->flush();

            return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
        }

        return $this->render('package/abandon.html.twig', [
            'package' => $package,
            'form' => $form,
        ]);
    }

    #[Route(path: '/packages/{name:package}/unabandon', name: 'unabandon_package', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['POST'])]
    public function unabandonAction(#[MapEntity] Package $package, #[CurrentUser] ?User $user = null): RedirectResponse
    {
        $this->denyAccessUnlessGranted(PackageActions::Abandon->value, $package);

        $package->setAbandoned(false);
        $package->setReplacementPackage(null);
        $this->eventDispatcher->dispatch(new PackageUnabandonedEvent($package, AbandonmentReason::Manual));

        $package->setIndexedAt(null);
        $package->setCrawledAt(new \DateTimeImmutable());
        $package->setUpdatedAt(new \DateTimeImmutable());
        $package->markForDump();

        $em = $this->getEM();
        $em->flush();

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/packages/{name}/stats.{_format}', name: 'view_package_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX, '_format' => '(json)'], defaults: ['_format' => 'html'])]
    public function statsAction(Request $req, string $name): Response
    {
        if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
            return new Response('This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }

        if ($resp = $this->blockAbusers($req)) {
            return $resp;
        }

        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }
        $this->denyAccessToSuppressedPackage($package);

        $versions = $this->getEM()->getRepository(Version::class)->getVersionListForPackage($package);
        usort($versions, Package::class.'::sortVersions');
        $date = $this->guessStatsStartDate($package);
        $data = [
            'downloads' => $this->downloadManager->getDownloads($package),
            'versions' => $versions,
            'average' => $this->guessStatsAverage($date),
            'date' => $date->format('Y-m-d'),
        ];

        if ($req->getRequestFormat() === 'json') {
            $data['versions'] = array_map(static fn (VersionListItem $version): string => $version->getVersion(), $data['versions']);

            return new JsonResponse($data);
        }

        $data['package'] = $package;
        $data['releaseChart'] = $this->computeReleaseChart($versions);

        $expandedVersion = reset($versions);
        $majorVersions = [];
        $foundExpandedVersion = false;
        foreach ($versions as $v) {
            if (!$v->isDevelopment()) {
                $majorVersions[] = $v->getMajorVersion();
                if (!$foundExpandedVersion) {
                    $expandedVersion = $v;
                    $foundExpandedVersion = true;
                }
            }
        }
        $data['majorVersions'] = $majorVersions ? array_merge(['all'], array_unique($majorVersions)) : [];
        $data['expandedId'] = $majorVersions ? 'major/all' : ($expandedVersion ? $expandedVersion->getId() : false);

        return $this->render('package/stats.html.twig', $data);
    }

    #[Route(path: '/packages/{name:package}/php-stats.{_format}', name: 'view_package_php_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX, '_format' => '(json)'], defaults: ['_format' => 'html'])]
    public function phpStatsAction(Request $req, #[MapEntity] Package $package): Response
    {
        if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
            return new Response('This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }
        $this->denyAccessToSuppressedPackage($package);

        $phpStatRepo = $this->getEM()->getRepository(PhpStat::class);
        $versions = $phpStatRepo->getStatVersions($package);
        $defaultVersion = $this->getEM()->getConnection()->fetchOne('SELECT normalizedVersion from package_version WHERE package_id = :id AND defaultBranch = 1', ['id' => $package->getId()]);

        usort($versions, static function (array $a, array $b) use ($defaultVersion): int {
            if ($defaultVersion === $a['version'] && $b['depth'] !== PhpStat::DEPTH_PACKAGE) {
                return -1;
            }
            if ($defaultVersion === $b['version'] && $a['depth'] !== PhpStat::DEPTH_PACKAGE) {
                return 1;
            }

            if ($a['depth'] !== $b['depth']) {
                return $a['depth'] <=> $b['depth'];
            }

            if ($a['depth'] === PhpStat::DEPTH_EXACT) {
                return $a['version'] <=> $b['version'];
            }

            return version_compare($b['version'], $a['version']);
        });

        $versionsFormatted = [];
        foreach ($versions as $index => $version) {
            if ($version['version'] === '') {
                $label = 'All';
            } elseif (str_ends_with($version['version'], '.9999999')) {
                $label = Preg::replace('{\.9999999$}', '.x-dev', $version['version']);
            } elseif (\in_array($version['depth'], [PhpStat::DEPTH_MINOR, PhpStat::DEPTH_MAJOR], true)) {
                $label = $version['version'].'.*';
            } else {
                $label = $version['version'];
            }
            $versionsFormatted[] = [
                'label' => $label,
                'version' => $version['version'] === '' ? 'all' : $version['version'],
                'depth' => match ($version['depth']) {
                    PhpStat::DEPTH_PACKAGE => 'package',
                    PhpStat::DEPTH_MAJOR => 'major',
                    PhpStat::DEPTH_MINOR => 'minor',
                    PhpStat::DEPTH_EXACT => 'exact',
                },
            ];
        }
        unset($versions);

        $date = $this->guessPhpStatsStartDate($package);
        $data = [
            'versions' => $versionsFormatted,
            'average' => $this->guessStatsAverage($date),
            'date' => $date->format('Y-m-d'),
        ];

        if ($req->getRequestFormat() === 'json') {
            return new JsonResponse($data);
        }

        $data['package'] = $package;

        $data['expandedVersion'] = $versionsFormatted ? reset($versionsFormatted)['version'] : null;

        return $this->render('package/php_stats.html.twig', $data);
    }

    #[Route(path: '/packages/{name}/php-stats/{type}/{version}.json', name: 'version_php_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX, 'type' => 'platform|effective', 'version' => Requirement::CATCH_ALL])]
    public function versionPhpStatsAction(Request $req, string $name, string $type, string $version): JsonResponse
    {
        if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
            return new JsonResponse(['status' => 'error', 'message' => 'This page is temporarily disabled, please come back later.'], Response::HTTP_BAD_GATEWAY);
        }

        try {
            $package = $this->getEM()
                ->getRepository(Package::class)
                ->getPackageByName($name);
        } catch (NoResultException $e) {
            return new JsonResponse(['status' => 'error', 'message' => 'Package not found'], Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessToSuppressedPackage($package);

        if ($from = $req->query->get('from')) {
            try {
                $from = new \DateTimeImmutable($from);
            } catch (\Exception) {
                return new JsonResponse(json_encode(['status' => 'error', 'message' => 'Invalid date format: '.$from], flags: JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_IGNORE), Response::HTTP_BAD_REQUEST, json: true);
            }
        } else {
            $from = $this->guessPhpStatsStartDate($package);
        }
        if ($to = $req->query->get('to')) {
            try {
                $to = new \DateTimeImmutable($to);
            } catch (\Exception) {
                return new JsonResponse(json_encode(['status' => 'error', 'message' => 'Invalid date format: '.$to], flags: JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_IGNORE), Response::HTTP_BAD_REQUEST, json: true);
            }
        } else {
            $to = new \DateTimeImmutable('today 00:00:00');
        }

        $average = $req->query->getString('average', $this->guessStatsAverage($from, $to));

        $phpStat = $this->getEM()->getRepository(PhpStat::class)->findOneBy(['package' => $package, 'type' => $type === 'platform' ? PhpStat::TYPE_PLATFORM : PhpStat::TYPE_PHP, 'version' => $version === 'all' ? '' : $version]);
        if (!$phpStat) {
            throw new NotFoundHttpException('No stats found for the requested version');
        }

        $datePoints = $this->createDatePoints($from, $to, $average);
        $series = [];
        $totals = array_fill(0, \count($datePoints), 0);

        $index = 0;
        foreach ($datePoints as $label => $values) {
            foreach ($phpStat->getData() as $seriesName => $seriesData) {
                $value = 0;
                foreach ($values as $valueKey) {
                    $value += $seriesData[$valueKey] ?? 0;
                }
                // average the value over the datapoints in this current label
                $value = (int) ceil($value / \count($values));

                $series[$seriesName][] = $value;
                $totals[$index] += $value;
            }
            $index++;
        }

        // filter out series which have only 0 values
        foreach ($series as $seriesName => $data) {
            foreach ($data as $value) {
                if ($value !== 0) {
                    continue 2;
                }
            }
            unset($series[$seriesName]);
        }

        // delete last datapoint or two if they are still 0 as the nightly job syncing the data in mysql may not have run yet
        for ($i = 0; $i < 2; $i++) {
            if (0 === $totals[\count($totals) - 1]) {
                unset($totals[\count($totals) - 1]);
                end($datePoints);
                unset($datePoints[key($datePoints)]);
                foreach ($series as $seriesName => $data) {
                    unset($series[$seriesName][\count($data) - 1]);
                }
            }
        }

        uksort($series, static function ($a, $b): int {
            if ($a === 'hhvm') {
                return 1;
            }
            if ($b === 'hhvm') {
                return -1;
            }

            return $b <=> $a;
        });

        $datePoints = [
            'labels' => array_keys($datePoints),
            'values' => $series,
        ];

        $datePoints['average'] = $average;

        if (empty($datePoints['labels']) && empty($datePoints['values'])) {
            $datePoints['labels'][] = date('Y-m-d');
            $datePoints['values'][] = [0];
        }

        $response = new JsonResponse($datePoints);
        if (!self::isSuppressed($package)) {
            $response->setSharedMaxAge(1800);
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $response;
    }

    #[Route(path: '/packages/{name}/dependents.{_format}', name: 'view_package_dependents', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_OR_EXT_REGEX, '_format' => '(html|json)'], defaults: ['_format' => 'html'])]
    public function dependentsAction(Request $req, LoggerInterface $logger, string $name): Response
    {
        if (!Killswitch::isEnabled(Killswitch::LINKS_ENABLED)) {
            return $this->listingErrorResponse($req, 'This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }

        if ($resp = $this->blockAbusers($req)) {
            return $resp;
        }

        $isJson = $req->getRequestFormat() === 'json';

        $perPage = 15;
        if ($isJson) {
            $perPage = 100;
        }

        $page = max(1, min($req->query->getInt('page', 1), 1_000_000));

        // json defaults to the order it can iterate cheaply, html to the one worth reading: an
        // anonymous visitor only ever sees three pages, and 45 arbitrary packages out of 105k is
        // no use to anyone.
        $orderBy = $req->query->getString('order_by', $isJson ? 'none' : 'downloads');
        if ($orderBy === 'name') {
            if (!$isJson) {
                return $this->redirectToRoute('view_package_dependents', ['name' => $name, 'requires' => $req->query->getString('requires', 'all')]);
            }

            return $this->listingErrorResponse($req, 'Ordering by name has been removed. Use order_by=none to iterate the whole list, or order_by=downloads for the most installed dependents (max '.self::MAX_SORTED_LISTING_PAGE.' pages).', Response::HTTP_BAD_REQUEST);
        }
        if (!\in_array($orderBy, ['none', 'downloads'], true)) {
            throw new BadRequestHttpException('Invalid order_by parameter provided');
        }

        if ($req->getRequestFormat() === 'html' && $page > 3 && $this->getUser() === null) {
            return new Response('<html>You must <a href="'.$this->generateUrl('login').'">log in</a> to access this page.', Response::HTTP_FORBIDDEN);
        }
        // Sorting cannot be paged cheaply - the whole set is sorted however shallow the page - and
        // past the first few pages a download ranking is not telling anyone anything anyway.
        if ($isJson && $orderBy === 'none' && $page > 1) {
            return $this->listingErrorResponse($req, 'This listing is not paged by number, follow the next url in the response to iterate it.', Response::HTTP_BAD_REQUEST);
        }
        if ($orderBy === 'downloads' && $page > self::MAX_SORTED_LISTING_PAGE) {
            return $this->listingErrorResponse($req, 'A sorted listing cannot be paged beyond page '.self::MAX_SORTED_LISTING_PAGE.'. Use order_by=none to iterate the whole list.', Response::HTTP_BAD_REQUEST);
        }

        $requires = $req->query->getString('requires', 'all');
        $requireType = match ($requires) {
            'require' => Dependent::TYPE_REQUIRE,
            'require-dev' => Dependent::TYPE_REQUIRE_DEV,
            'all' => null,
            default => throw new BadRequestHttpException('Invalid requires parameter provided'),
        };

        $repo = $this->getEM()->getRepository(Package::class);
        $degraded = false;
        $cursor = null;
        $depCount = 0;

        // json walks the unsorted listing by cursor, which costs the same wherever it has got to.
        // html pages it by number like any other listing - with nothing to sort, an offset is only
        // a few more entries of the same index range.
        $useCursor = $isJson && $orderBy === 'none';

        // the count only feeds the numbered pager, and it is a 7.8k row scan of its own
        if (!$useCursor) {
            try {
                $depCount = $repo->getDependentCount($name, $requireType, cached: false);
            } catch (DriverException $e) {
                // a count has no cheaper variant to fall back to, unlike the listing below
                if (!self::isStatementTimeout($e)) {
                    throw $e;
                }

                $logger->warning('Dependents count timed out', ['package' => $name, 'requires' => $requires]);

                return $this->listingTooExpensiveResponse($req);
            }
        }

        try {
            if ($orderBy === 'none') {
                $after = $req->query->getInt('after');
                $result = $repo->getDependentsUnsorted(
                    $name,
                    $useCursor && $after > 0 ? $after : null,
                    $useCursor ? 0 : ($page - 1) * $perPage,
                    $perPage,
                    $requireType,
                );
                $packages = $result['packages'];
                $cursor = $result['cursor'];
            } else {
                $packages = $repo->getDependents($name, ($page - 1) * $perPage, $perPage, $orderBy, $requireType);
            }
        } catch (DriverException $e) {
            if (!self::isStatementTimeout($e)) {
                throw $e;
            }

            $logger->warning('Dependents listing timed out', ['package' => $name, 'page' => $page, 'orderBy' => $orderBy, 'requires' => $requires]);

            // The unsorted listing is the cheap one, so a sorted page that gives up degrades into
            // it rather than into a second attempt at the same sort. Not offered as json: a client
            // cannot see the warning that the order it asked for is not the order it got.
            if ($isJson || $orderBy === 'none') {
                return $this->listingTooExpensiveResponse($req);
            }

            try {
                $result = $repo->getDependentsUnsorted($name, null, ($page - 1) * $perPage, $perPage, $requireType);
            } catch (DriverException $retry) {
                if (!self::isStatementTimeout($retry)) {
                    throw $retry;
                }

                return $this->listingTooExpensiveResponse($req);
            }

            $packages = $result['packages'];
            // $orderBy stays what was asked for: it is still what the url says and what the pager
            // links will request. $degraded is what the banner keys off, and it leaves the none
            // tab a link, so the reader has a way out of the sort that just failed.
            $degraded = true;
        }

        try {
            $defaultBranchRequires = $repo->getDefaultBranchRequireFor(array_column($packages, 'name'), $name);
        } catch (DriverException $e) {
            if (!self::isStatementTimeout($e)) {
                throw $e;
            }

            // unlike the queries above this one only annotates rows we already have, so the listing
            // is still worth rendering - dropping the requirement beats a 503 for the whole page
            $logger->warning('Dependents requirement lookup timed out', ['package' => $name, 'page' => $page, 'requires' => $requires]);

            $defaultBranchRequires = [];
        }

        foreach ($packages as $index => $pkg) {
            if (isset($defaultBranchRequires[$pkg['name']])) {
                if ($req->getRequestFormat() === 'json') {
                    $packages[$index]['require'] = $defaultBranchRequires[$pkg['name']];
                } else {
                    $packages[$index]['meta'] = 'Latest version requires '.$name.' '.$defaultBranchRequires[$pkg['name']];
                }
            }
        }

        // the sorted listing refuses pages past the cap, so the pager must not offer them: this
        // drives both the numbered html links and the json next url. The count in the header is
        // still the real total.
        $pagerCount = $orderBy === 'downloads' ? min($depCount, self::MAX_SORTED_LISTING_PAGE * $perPage) : $depCount;
        $paginator = new Pagerfanta(new FixedAdapter($pagerCount, $packages));
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage($perPage);
        $paginator->setCurrentPage($page);

        if ($req->getRequestFormat() === 'json') {
            $data = [
                'packages' => $paginator->getCurrentPageResults(),
            ];
            Assert::isArray($data['packages']);
            $meta = $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $data['packages']);
            foreach ($data['packages'] as $index => $package) {
                $data['packages'][$index]['downloads'] = $meta['downloads'][$package['id']];
                $data['packages'][$index]['favers'] = $meta['favers'][$package['id']];
            }

            $nextParams = ['name' => $name, '_format' => 'json', 'order_by' => $orderBy, 'requires' => $requires];
            if ($useCursor) {
                // a null cursor is the end of the set, so the link simply stops being offered
                if (null !== $cursor) {
                    $data['next'] = $this->generateUrl('view_package_dependents', ['after' => $cursor] + $nextParams, UrlGeneratorInterface::ABSOLUTE_URL);
                }
            } elseif ($paginator->hasNextPage()) {
                $data['next'] = $this->generateUrl('view_package_dependents', ['page' => $page + 1] + $nextParams, UrlGeneratorInterface::ABSOLUTE_URL);
            }
            $data['unordered'] = $this->generateUrl('view_package_dependents', ['name' => $name, '_format' => 'json', 'order_by' => 'none', 'requires' => $requires], UrlGeneratorInterface::ABSOLUTE_URL);
            $data['ordered_by_downloads'] = $this->generateUrl('view_package_dependents', ['name' => $name, '_format' => 'json', 'order_by' => 'downloads', 'requires' => $requires], UrlGeneratorInterface::ABSOLUTE_URL);

            return new JsonResponse($data);
        }

        $data['packages'] = $paginator;
        $data['count'] = $depCount;

        $data['meta'] = $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $data['packages']);
        $data['name'] = $name;
        $data['order_by'] = $orderBy;
        $data['requires'] = $requires;
        $data['degraded'] = $degraded;

        return $this->render('package/dependents.html.twig', $data);
    }

    #[Route(path: '/packages/{name}/suggesters.{_format}', name: 'view_package_suggesters', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_OR_EXT_REGEX, '_format' => '(html|json)'], defaults: ['_format' => 'html'])]
    public function suggestersAction(Request $req, LoggerInterface $logger, string $name): Response
    {
        if (!Killswitch::isEnabled(Killswitch::LINKS_ENABLED)) {
            return $this->listingErrorResponse($req, 'This page is temporarily disabled, please come back later.', Response::HTTP_BAD_GATEWAY);
        }

        if ($resp = $this->blockAbusers($req)) {
            return $resp;
        }

        $page = max(1, $req->query->getInt('page', 1));
        if ($req->getRequestFormat() === 'html' && $page > 3 && $this->getUser() === null) {
            return new Response('<html>You must <a href="'.$this->generateUrl('login').'">log in</a> to access this page.', Response::HTTP_FORBIDDEN);
        }
        if ($req->getRequestFormat() === 'json' && $page > self::MAX_JSON_LISTING_PAGE) {
            return $this->listingErrorResponse($req, 'This listing cannot be paged beyond page '.self::MAX_JSON_LISTING_PAGE.'.', Response::HTTP_BAD_REQUEST);
        }

        $perPage = 15;
        if ($req->getRequestFormat() === 'json') {
            $perPage = 100;
        }

        $repo = $this->getEM()->getRepository(Package::class);
        // uncached, see dependentsAction
        try {
            $suggestCount = $repo->getSuggestCount($name, cached: false);
            $packages = $repo->getSuggests($name, ($page - 1) * $perPage, $perPage);
        } catch (DriverException $e) {
            if (!self::isStatementTimeout($e)) {
                throw $e;
            }

            $logger->warning('Suggesters listing timed out', ['package' => $name, 'page' => $page]);

            return $this->listingTooExpensiveResponse($req);
        }

        $paginator = new Pagerfanta(new FixedAdapter($suggestCount, $packages));
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage($perPage);
        $paginator->setCurrentPage($page);

        if ($req->getRequestFormat() === 'json') {
            $data = [
                'packages' => $paginator->getCurrentPageResults(),
            ];
            Assert::isArray($data['packages']);
            $meta = $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $data['packages']);
            foreach ($data['packages'] as $index => $package) {
                $data['packages'][$index]['downloads'] = $meta['downloads'][$package['id']];
                $data['packages'][$index]['favers'] = $meta['favers'][$package['id']];
            }

            if ($paginator->hasNextPage()) {
                $data['next'] = $this->generateUrl('view_package_suggesters', ['name' => $name, 'page' => $page + 1, '_format' => 'json'], UrlGeneratorInterface::ABSOLUTE_URL);
            }

            return new JsonResponse($data);
        }

        $data['packages'] = $paginator;
        $data['count'] = $suggestCount;

        $data['meta'] = $this->getPackagesMetadata($this->favoriteManager, $this->downloadManager, $data['packages']);
        $data['name'] = $name;

        return $this->render('package/suggesters.html.twig', $data);
    }

    #[Route(path: '/packages/{name:package}/stats/all.json', name: 'package_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX])]
    public function overallStatsAction(Request $req, #[MapEntity] Package $package): JsonResponse
    {
        return $this->computeStats($req, $package);
    }

    #[Route(path: '/packages/{name:package}/stats/major/{majorVersion}.json', name: 'major_version_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX, 'majorVersion' => '(all|[0-9]+?)'])]
    public function majorVersionStatsAction(Request $req, #[MapEntity] Package $package, string $majorVersion): JsonResponse
    {
        return $this->computeStats($req, $package, null, $majorVersion);
    }

    #[Route(path: '/packages/{name:package}/stats/{version}.json', name: 'version_stats', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_REGEX, 'version' => '.+?'])]
    public function versionStatsAction(Request $req, #[MapEntity] Package $package, string $version): JsonResponse
    {
        $normalizer = new VersionParser();
        try {
            $normVersion = $normalizer->normalize($version);
        } catch (\UnexpectedValueException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $version = $this->getEM()->getRepository(Version::class)->findOneBy([
            'package' => $package,
            'normalizedVersion' => $normVersion,
        ]);

        if (!$version) {
            throw new NotFoundHttpException();
        }

        return $this->computeStats($req, $package, $version);
    }

    private function computeStats(Request $req, Package $package, ?Version $version = null, ?string $majorVersion = null): JsonResponse
    {
        if (!Killswitch::isEnabled(Killswitch::DOWNLOADS_ENABLED)) {
            return new JsonResponse(['status' => 'error', 'message' => 'This page is temporarily disabled, please come back later.'], Response::HTTP_BAD_GATEWAY);
        }
        $this->denyAccessToSuppressedPackage($package);

        if ($resp = $this->blockAbusers($req)) {
            return $resp;
        }

        if ($from = $req->query->get('from')) {
            try {
                $from = new \DateTimeImmutable($from);
            } catch (\Exception) {
                return new JsonResponse(json_encode(['status' => 'error', 'message' => 'Invalid date format: '.$from], flags: JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_IGNORE), Response::HTTP_BAD_REQUEST, json: true);
            }
        } else {
            $from = $this->guessStatsStartDate($version ?: $package);
        }
        if ($to = $req->query->get('to')) {
            try {
                $to = new \DateTimeImmutable($to);
            } catch (\Exception) {
                return new JsonResponse(json_encode(['status' => 'error', 'message' => 'Invalid date format: '.$to], flags: JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_IGNORE), Response::HTTP_BAD_REQUEST, json: true);
            }
        } else {
            $to = new \DateTimeImmutable('-2days 00:00:00');
        }
        $average = $req->query->getString('average', $this->guessStatsAverage($from, $to));

        $dlData = [];
        if (null !== $majorVersion) {
            if ($majorVersion === 'all') {
                $dlData = $this->getEM()->getRepository(Download::class)->findDataByMajorVersions($package);
            } else {
                if (!is_numeric($majorVersion)) {
                    throw new BadRequestHttpException('Major version should be an int or "all"');
                }
                $dlData = $this->getEM()->getRepository(Download::class)->findDataByMajorVersion($package, (int) $majorVersion);
            }
        } elseif (null !== $version) {
            $downloads = $this->getEM()->getRepository(Download::class)->findOneBy(['id' => $version->getId(), 'type' => Download::TYPE_VERSION]);
            $dlData[$version->getVersion()] = $downloads ? $downloads->getData() : [];
        } else {
            $downloads = $this->getEM()->getRepository(Download::class)->findOneBy(['id' => $package->getId(), 'type' => Download::TYPE_PACKAGE]);
            $dlData[$package->getName()] = $downloads ? $downloads->getData() : [];
        }

        $datePoints = $this->createDatePoints($from, $to, $average);
        $series = [];

        foreach ($datePoints as $values) {
            foreach ($dlData as $seriesName => $seriesData) {
                $value = 0;
                foreach ($values as $valueKey) {
                    $dayValue = $seriesData[$valueKey] ?? 0;
                    // hydrated json is not validated, so a corrupt blob can hold a non-number here
                    if (!is_numeric($dayValue)) {
                        continue;
                    }
                    $value += $dayValue;
                }
                $series[$seriesName][] = ceil($value / \count($values));
            }
        }

        $datePoints = [
            'labels' => array_keys($datePoints),
            'values' => $series,
        ];

        $datePoints['average'] = $average;

        if (empty($datePoints['labels']) && empty($datePoints['values'])) {
            $datePoints['labels'][] = date('Y-m-d');
            $datePoints['values'][] = [0];
        }

        // cast so values stays a JSON object: series named 0, 1, ... would otherwise encode as a list
        $datePoints['values'] = (object) $datePoints['values'];

        $response = new JsonResponse($datePoints);
        if (!self::isSuppressed($package)) {
            $response->setSharedMaxAge(1800);
            $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        }

        return $response;
    }

    #[Route(path: '/packages/{name}/advisories', name: 'view_package_advisories', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_OR_EXT_REGEX])]
    public function securityAdvisoriesAction(Request $request, string $name): Response
    {
        /** @var SecurityAdvisoryRepository $repo */
        $repo = $this->getEM()->getRepository(SecurityAdvisory::class);
        $securityAdvisories = $this->filterVisibleAdvisories($repo->findByPackageName($name));

        $data = [];
        $data['name'] = $name;

        if ($versionId = $request->query->getInt('version')) {
            $version = $this->getEM()->getRepository(Version::class)->findOneBy([
                'name' => $name,
                'id' => $versionId,
            ]);
            if ($version) {
                $versionSecurityAdvisories = [];
                $versionParser = new VersionParser();
                foreach ($securityAdvisories as $advisory) {
                    if ($advisory->isBlocked()) {
                        continue;
                    }
                    try {
                        $affectedVersionConstraint = $versionParser->parseConstraints($advisory->getAffectedVersions());
                    } catch (\UnexpectedValueException) {
                        // ignore parsing errors, advisory must be invalid
                        continue;
                    }
                    if ($affectedVersionConstraint->matches(new Constraint('=', $version->getNormalizedVersion()))) {
                        $versionSecurityAdvisories[] = $advisory;
                    }
                }

                $data['version'] = $version->getVersion();
                $securityAdvisories = $versionSecurityAdvisories;
            }
        }

        $data['securityAdvisories'] = $securityAdvisories;
        $data['count'] = \count($securityAdvisories);

        return $this->render('package/security_advisories.html.twig', $data);
    }

    // GitHub does not report every advisory change to the update check, so maintainers can force a fetch
    #[IsGranted('ROLE_USER')]
    #[IsCsrfTokenValid('fetch_advisories', tokenKey: 'token')]
    #[Route(path: '/packages/{name}/advisories/fetch', name: 'fetch_package_advisories', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['POST'])]
    public function fetchSecurityAdvisoriesAction(Request $req, string $name): Response
    {
        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $this->denyAccessUnlessGranted(PackageActions::Update->value, $package);

        if ($package->isFrozen()) {
            $this->addFlash('error', 'Advisories cannot be fetched for a frozen package.');
        } elseif (null === GitHubRepositorySecurityAdvisoriesSource::getRepositoryId($package->getRemoteId())) {
            $this->addFlash('error', 'Advisories can only be fetched for packages hosted on GitHub. If this one is, update it first so Packagist learns its GitHub repository.');
        } else {
            $this->scheduler->scheduleRepositorySecurityAdvisories($package);
            $this->addFlash('success', 'The advisories published in the GitHub repository will be fetched shortly.');
        }

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/security-advisories/', name: 'security_advisories', methods: ['GET', 'POST'])]
    public function securityAdvisoriesIndexAction(Request $request): Response
    {
        $id = $request->request->getString('id');
        if (trim($id) !== '') {
            return $this->redirectToRoute('view_advisory', ['id' => trim($id)]);
        }

        return $this->render('web/security_advisories.html.twig');
    }

    #[Route(path: '/security-advisories/{id}', name: 'view_advisory', methods: ['GET'])]
    public function securityAdvisoryAction(Request $request, string $id): Response
    {
        $repo = $this->getEM()->getRepository(SecurityAdvisory::class);
        if (str_starts_with($id, 'CVE-')) {
            $securityAdvisories = $repo->findBy(['cve' => $id]);
        } elseif (str_starts_with($id, 'GHSA-')) {
            $securityAdvisories = $repo->findByGitHubAdvisoryId($id);
        } else {
            $securityAdvisories = array_filter([$repo->findOneBy(['packagistAdvisoryId' => $id])]);
        }
        $securityAdvisories = $this->filterVisibleAdvisories($securityAdvisories);

        if (0 === \count($securityAdvisories)) {
            throw new NotFoundHttpException();
        }

        return $this->render('package/security_advisory.html.twig', ['securityAdvisories' => $securityAdvisories, 'id' => $id]);
    }

    /**
     * Blocked advisories are only shown to the package's maintainers and to admins
     *
     * @param SecurityAdvisory[] $advisories
     *
     * @return list<SecurityAdvisory>
     */
    private function filterVisibleAdvisories(array $advisories): array
    {
        $isAdmin = $this->isGranted('ROLE_ADMIN_SECURITY_ADVISORIES');
        $canEdit = [];

        return array_values(array_filter($advisories, function (SecurityAdvisory $advisory) use ($isAdmin, &$canEdit): bool {
            if (!$advisory->isBlocked() || $isAdmin) {
                return true;
            }

            $name = $advisory->getPackageName();
            if (!isset($canEdit[$name])) {
                $package = $this->getEM()->getRepository(Package::class)->findOneBy(['name' => $name]);
                $canEdit[$name] = null !== $package && $this->isGranted(PackageActions::Edit->value, $package);
            }

            return $canEdit[$name];
        }));
    }

    #[Route(path: '/packages/{name}/filter-lists/{list}/', name: 'view_package_filter_lists', methods: ['GET'], requirements: ['name' => Package::PACKAGE_NAME_OR_EXT_REGEX, 'list' => new EnumRequirement(FilterLists::class)])]
    public function filterListsAction(Request $request, string $name, FilterLists $list): Response
    {
        /** @var FilterListEntryRepository $repo */
        $repo = $this->getEM()->getRepository(FilterListEntry::class);
        $entries = $repo->getPackageEntries($name, $list);

        $data = [];
        $data['name'] = $name;

        if ($versionId = $request->query->getInt('version')) {
            $version = $this->getEM()->getRepository(Version::class)->findOneBy([
                'name' => $name,
                'id' => $versionId,
            ]);
            if ($version) {
                $versionEntries = [];
                $versionParser = new VersionParser();
                foreach ($entries as $entry) {
                    try {
                        $affectedVersionConstraint = $versionParser->parseConstraints($entry->getVersion());
                    } catch (\UnexpectedValueException) {
                        // ignore parsing errors, advisory must be invalid
                        continue;
                    }
                    if ($affectedVersionConstraint->matches(new Constraint('=', $version->getNormalizedVersion()))) {
                        $versionEntries[] = $entry;
                    }
                }

                $data['version'] = $version->getVersion();
                $entries = $versionEntries;
            }
        }

        $data['entries'] = $entries;
        $data['count'] = \count($entries);
        $data['list'] = $list;

        return $this->render('package/filter_list_entries.html.twig', $data);
    }

    /**
     * Staff-only history of every package:updates job of one package, with each run's log and raw
     * payload/result. Gated on the role, not the PackageActions::Update voter, as that voter also grants
     * maintainers and the history exposes internal exception classes/messages. Frozen and suppressed
     * packages stay viewable here (unlike viewPackageAction) as that is when the log is most needed.
     */
    #[IsGranted('ROLE_UPDATE_PACKAGES')]
    #[Route(path: '/packages/{name}/update-history', name: 'view_package_update_history', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['GET'])]
    public function updateHistoryAction(Request $req, string $name, JobRepository $jobRepository): Response
    {
        $package = $this->getPackageByName($req, $name);
        if ($package instanceof Response) {
            return $package;
        }

        $jobs = new Pagerfanta(new QueryAdapter($jobRepository->getPackageUpdateJobsQueryBuilder($package->getId()), false, false));
        $jobs->setNormalizeOutOfRangePages(true);
        $jobs->setMaxPerPage(20);
        $jobs->setCurrentPage(max(1, $req->query->getInt('page', 1)));

        return $this->render('package/update_history.html.twig', [
            'package' => $package,
            'jobs' => $jobs,
        ]);
    }

    /**
     * Shared by the submit form and its fetch-info check step, which must agree on what is valid.
     *
     * @return FormInterface<Package>
     */
    private function createSubmitForm(Package $package, ?string $action = null): FormInterface
    {
        $options = ['allow_maintainer_selection' => $this->isGranted(PackageActions::AdminSubmit->value, $package)];
        if ($action !== null) {
            $options['action'] = $action;
        }

        return $this->createForm(PackageType::class, $package, $options);
    }

    /**
     * @return FormInterface<MaintainerRequest>
     */
    private function createAddMaintainerForm(Package $package): FormInterface
    {
        $maintainerRequest = new MaintainerRequest();

        return $this->createForm(AddMaintainerRequestType::class, $maintainerRequest);
    }

    /**
     * @return FormInterface<MaintainerRequest>
     */
    private function createRemoveMaintainerForm(Package $package): FormInterface
    {
        $maintainerRequest = new MaintainerRequest();

        return $this->createForm(RemoveMaintainerRequestType::class, $maintainerRequest, [
            'package' => $package,
        ]);
    }

    /**
     * @return FormInterface<TransferPackageRequest>
     */
    private function createTransferPackageForm(Package $package): FormInterface
    {
        $transferRequest = new TransferPackageRequest(clone $package->getMaintainers());

        return $this->createForm(TransferPackageRequestType::class, $transferRequest, [
            'allow_immediate_removal' => $this->isGranted('ROLE_EDIT_PACKAGES'),
        ]);
    }

    /**
     * @return FormInterface<array{}>
     */
    private function createDeletePackageForm(Package $package): FormInterface
    {
        return $this->createFormBuilder([])->getForm();
    }

    private static function isStatementTimeout(DriverException $e): bool
    {
        return $e->getCode() === self::ER_QUERY_TIMEOUT;
    }

    private function listingTooExpensiveResponse(Request $req): Response
    {
        // Retry-After so crawlers back off rather than re-spend the statement timeout immediately
        return $this->listingErrorResponse(
            $req,
            'This listing is too large to sort right now, please try again later.',
            Response::HTTP_SERVICE_UNAVAILABLE,
            ['Retry-After' => 300],
        );
    }

    /**
     * @param array<string, string|int> $headers
     */
    private function listingErrorResponse(Request $req, string $message, int $status, array $headers = []): Response
    {
        if ($req->getRequestFormat() === 'json') {
            return new JsonResponse(['status' => 'error', 'message' => $message], $status, $headers);
        }

        return new Response($message, $status, $headers);
    }

    private static function isSuppressed(Package $package): bool
    {
        return $package->getFreezeReason()?->suppressesPackage() ?? false;
    }

    /**
     * Responses showing a suppressed package to a moderator must not go into a shared cache.
     */
    private function canViewPackage(Package $package): bool
    {
        return !self::isSuppressed($package) || $this->isGranted('ROLE_DISABLE_PACKAGES');
    }

    private function denyAccessToSuppressedPackage(Package $package): void
    {
        if (!$this->canViewPackage($package)) {
            throw new NotFoundHttpException('This package has been frozen');
        }
    }

    private function getPackageByName(Request $req, string $name): Package|Response
    {
        $repo = $this->getEM()->getRepository(Package::class);

        try {
            return $repo->getPackageByName($name);
        } catch (NoResultException) {
            if ('json' === $req->getRequestFormat()) {
                return new JsonResponse(['status' => 'error', 'message' => 'Package not found'], Response::HTTP_NOT_FOUND);
            }

            if ($repo->findProviders($name)) {
                return $this->redirectToRoute('view_providers', ['name' => $name]);
            }

            return $this->redirectToRoute('search_web', ['q' => $name, 'reason' => 'package_not_found']);
        }
    }

    /**
     * @return array<string, string[]>
     */
    private function createDatePoints(\DateTimeImmutable $from, \DateTimeImmutable $to, string $average): array
    {
        $interval = $this->getStatsInterval($average);

        $dateKey = 'Ymd';
        $dateFormat = $average === 'monthly' ? 'Y-m' : 'Y-m-d';
        $dateJump = '+1day';

        $nextDataPointLabel = $from->format($dateFormat);

        if ($average === 'monthly') {
            $nextDataPoint = new \DateTimeImmutable('first day of '.$from->format('Y-m'));
            $nextDataPoint = $nextDataPoint->modify($interval);
        } else {
            $nextDataPoint = $from->modify($interval);
        }

        $datePoints = [];
        while ($from <= $to) {
            $datePoints[$nextDataPointLabel][] = $from->format($dateKey);

            $from = $from->modify($dateJump);
            if ($from >= $nextDataPoint) {
                $nextDataPointLabel = $from->format($dateFormat);
                $nextDataPoint = $from->modify($interval);
            }
        }

        return $datePoints;
    }

    /**
     * @param VersionSummary[] $versions
     *
     * @return array<string, int>
     */
    private function computeReleaseChart(array $versions): array
    {
        $releaseChart = [];
        $statsRecordDate = new \DateTimeImmutable(self::RELEASES_RECORD_DATE);
        foreach ($versions as $version) {
            $releasedAt = $version->getReleasedAt();
            if ($version->isDevelopment() || $version->isSoftDeleted() || null === $releasedAt || $releasedAt < $statsRecordDate) {
                continue;
            }
            $month = $releasedAt->format('Y-m');
            $releaseChart[$month] = ($releaseChart[$month] ?? 0) + 1;
        }
        ksort($releaseChart);

        return $releaseChart;
    }

    private function guessStatsStartDate(Package|Version $packageOrVersion): \DateTimeImmutable
    {
        if ($packageOrVersion instanceof Package) {
            $date = \DateTimeImmutable::createFromInterface($packageOrVersion->getCreatedAt());
        } elseif ($packageOrVersion->getReleasedAt()) {
            $date = \DateTimeImmutable::createFromInterface($packageOrVersion->getReleasedAt());
        } else {
            throw new \LogicException('Version with release date expected');
        }

        $statsRecordDate = new \DateTimeImmutable(self::STATS_RECORD_DATE);
        if ($date < $statsRecordDate) {
            $date = $statsRecordDate;
        }

        return $date->setTime(0, 0, 0);
    }

    private function guessPhpStatsStartDate(Package $package): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromInterface($package->getCreatedAt());

        $statsRecordDate = new \DateTimeImmutable('2021-05-18 00:00:00');
        if ($date < $statsRecordDate) {
            $date = $statsRecordDate;
        }

        return $date->setTime(0, 0, 0);
    }

    private function guessStatsAverage(\DateTimeImmutable $from, ?\DateTimeImmutable $to = null): string
    {
        if ($to === null) {
            $to = new \DateTimeImmutable('-2 days');
        }
        if ($from < $to->modify('-48months')) {
            $average = 'monthly';
        } elseif ($from < $to->modify('-7months')) {
            $average = 'weekly';
        } else {
            $average = 'daily';
        }

        return $average;
    }

    private function getStatsInterval(string $average): string
    {
        $intervals = [
            'monthly' => '+1month',
            'weekly' => '+7days',
            'daily' => '+1day',
        ];

        if (!isset($intervals[$average])) {
            throw new BadRequestHttpException();
        }

        return $intervals[$average];
    }
}
