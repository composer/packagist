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

use App\Log\Display\TransparencyLogDisplayFactory;
use App\Log\TransparencyLogEventType;
use App\Entity\PackageTransparencyLogRepository;
use App\Entity\UserRepository;
use App\QueryFilter\QueryFilterInterface;
use App\QueryFilter\TransparencyLog\ActorFilter;
use App\QueryFilter\TransparencyLog\DateTimeFromFilter;
use App\QueryFilter\TransparencyLog\DateTimeToFilter;
use App\QueryFilter\TransparencyLog\EventFilter;
use App\QueryFilter\TransparencyLog\PackageNameFilter;
use App\QueryFilter\TransparencyLog\EventTypeFilter;
use App\QueryFilter\TransparencyLog\UserFilter;
use App\QueryFilter\TransparencyLog\UserIdFilter;
use App\QueryFilter\TransparencyLog\VendorFilter;
use BabDev\PagerfantaBundle\Position\PositionResolver;
use Pagerfanta\CursorPagerfanta;
use Pagerfanta\Doctrine\ORM\CursorQueryAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TransparencyLogController extends Controller
{
    private const int PER_PAGE = 20;

    #[IsGranted('ROLE_USER')]
    #[Route(path: '/transparency-log', name: 'view_transparency_log', methods: ['GET'])]
    public function viewTransparencyLog(Request $request, PackageTransparencyLogRepository $repository, TransparencyLogDisplayFactory $displayFactory, PositionResolver $positionResolver, UserRepository $userRepository): Response
    {
        // Auditors see everything; the temporarily-hidden types stay hidden for everyone else.
        $includeHiddenTypes = $this->isGranted('ROLE_AUDITOR');

        $dateTimeFromFilter = DateTimeFromFilter::fromQuery($request->query);
        $dateTimeToFilter = DateTimeToFilter::fromQuery($request->query);
        $userIdFilter = UserIdFilter::fromQuery($request->query);

        // An account event has one entry per package the user maintains. Views filtered by vendor,
        // package name or event (the "and N more packages" link) show every entry, all other views
        // show the event once.
        $packageScopedFilters = [
            VendorFilter::fromQuery($request->query),
            PackageNameFilter::fromQuery($request->query),
            EventFilter::fromQuery($request->query),
        ];
        $showAccountEventsOnce = array_all(
            $packageScopedFilters,
            static fn (QueryFilterInterface $filter): bool => \in_array($filter->getSelectedValue(), [null, ''], true),
        );

        /** @var QueryFilterInterface[] $filters */
        $filters = [
            EventTypeFilter::fromQuery($request->query, $includeHiddenTypes),
            ActorFilter::fromQuery($request->query),
            UserFilter::fromQuery($request->query),
            $userIdFilter,
            ...$packageScopedFilters,
            $dateTimeFromFilter,
            $dateTimeToFilter,
        ];

        $qb = $repository->getQueryBuilderForPublicView($includeHiddenTypes, $showAccountEventsOnce);

        $selectedFilters = [];
        foreach ($filters as $filter) {
            $filter->filter($qb);
            $selectedFilters[$filter->getKey()] = $filter->getSelectedValue();
        }

        // Keyset pagination, as counting or offsetting through millions of rows costs seconds.
        // The bundle signs cursors and turns invalid ones into a 400.
        $paginator = new CursorPagerfanta(
            new CursorQueryAdapter($qb, fetchJoinCollection: false, useOutputWalkers: false),
            self::PER_PAGE,
            $positionResolver->resolveCursorPosition($request),
        );

        $entries = iterator_to_array($paginator->getCurrentPageResults(), false);
        $packageCounts = $showAccountEventsOnce ? $repository->countPackagesOfAccountEvents($entries) : [];

        return $this->render('log/transparency_log.html.twig', [
            'transparencyLogDisplays' => $displayFactory->build($entries, $packageCounts),
            'paginator' => $paginator,
            'selectableTypes' => $this->selectableTypes($includeHiddenTypes),
            'hiddenTypes' => $includeHiddenTypes ? TransparencyLogEventType::temporarilyHiddenTypes() : [],
            'selectedFilters' => $selectedFilters,
            'dateTimeFromFilter' => $dateTimeFromFilter,
            'dateTimeToFilter' => $dateTimeToFilter,
            'filteredAccount' => $userIdFilter->getSelectedValue() !== null ? $userRepository->find($userIdFilter->getSelectedValue()) : null,
        ]);
    }

    /**
     * @return array<string, list<TransparencyLogEventType>> types by category, in {@see TransparencyLogEventType::CATEGORY_ORDER}
     */
    private function selectableTypes(bool $includeHiddenTypes): array
    {
        $hidden = $includeHiddenTypes ? [] : TransparencyLogEventType::temporarilyHiddenTypes();

        $grouped = array_fill_keys(TransparencyLogEventType::CATEGORY_ORDER, []);
        foreach (TransparencyLogEventType::cases() as $type) {
            if (!\in_array($type, $hidden, true)) {
                $grouped[$type->category()][] = $type;
            }
        }

        return array_filter($grouped);
    }
}
