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

use App\Entity\AuditRecordRepository;
use App\Log\AuditLogEventType;
use App\Log\Display\AuditLogDisplayFactory;
use App\QueryFilter\AuditLog\ActorFilter;
use App\QueryFilter\AuditLog\DateTimeFromFilter;
use App\QueryFilter\AuditLog\DateTimeToFilter;
use App\QueryFilter\AuditLog\EventTypeFilter;
use App\QueryFilter\AuditLog\PackageNameFilter;
use App\QueryFilter\AuditLog\UserFilter;
use App\QueryFilter\AuditLog\VendorFilter;
use App\QueryFilter\QueryFilterInterface;
use App\Service\IpGeolocator;
use App\Service\IpLookupFailedException;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AdminAuditLogController extends Controller
{
    /**
     * Fetched on demand from the log tables, as IPinfo rate limits the lookups.
     */
    #[IsGranted('ROLE_AUDITOR')]
    #[Route(path: '/admin/ip-info/{ip}', name: 'admin_ip_info', requirements: ['ip' => '[0-9a-fA-F.:]+'], methods: ['GET'])]
    public function ipInfo(IpGeolocator $geolocator, string $ip): JsonResponse
    {
        if (filter_var($ip, \FILTER_VALIDATE_IP) === false) {
            throw $this->createNotFoundException('Not an IP address');
        }

        try {
            $location = $geolocator->lookup($ip);
        } catch (IpLookupFailedException) {
            return new JsonResponse(['error' => 'The lookup failed, try again later'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return new JsonResponse($location === null ? ['location' => null] : ['location' => [
            'countryCode' => $location->countryCode,
            'country' => $location->country,
            'asn' => $location->asn,
            'asName' => $location->asName,
        ]]);
    }

    #[IsGranted('ROLE_AUDITOR')]
    #[Route(path: '/admin/audit-log', name: 'admin_audit_log', methods: ['GET'])]
    public function viewAuditLogs(Request $request, AuditRecordRepository $auditRecordRepository, AuditLogDisplayFactory $displayFactory): Response
    {
        $dateTimeFromFilter = DateTimeFromFilter::fromQuery($request->query);
        $dateTimeToFilter = DateTimeToFilter::fromQuery($request->query);

        /** @var QueryFilterInterface[] $filters */
        $filters = [
            EventTypeFilter::fromQuery($request->query),
            ActorFilter::fromQuery($request->query, 'actor', true),
            UserFilter::fromQuery($request->query, 'user', true),
            VendorFilter::fromQuery($request->query, 'vendor', true),
            PackageNameFilter::fromQuery($request->query, 'package', true),
            $dateTimeFromFilter,
            $dateTimeToFilter,
        ];

        $qb = $auditRecordRepository->createQueryBuilder('a')
            ->orderBy('a.id', \SortDirection::Descending);

        foreach ($filters as $filter) {
            $filter->filter($qb);
        }

        $auditLogs = new Pagerfanta(new QueryAdapter($qb, false, false));
        $auditLogs->setNormalizeOutOfRangePages(true);
        $auditLogs->setMaxPerPage(20);
        $auditLogs->setCurrentPage(max(1, $request->query->getInt('page', 1)));

        $selectedFilters = [];
        foreach ($filters as $filter) {
            $selectedFilters[$filter->getKey()] = $filter->getSelectedValue();
        }

        return $this->render('admin/audit_log.html.twig', [
            'auditLogDisplays' => $displayFactory->build($auditLogs),
            'auditLogPaginator' => $auditLogs,
            'groupedTypes' => AuditLogEventType::casesByCategory(),
            'selectedFilters' => $selectedFilters,
            'dateTimeFromFilter' => $dateTimeFromFilter,
            'dateTimeToFilter' => $dateTimeToFilter,
        ]);
    }
}
