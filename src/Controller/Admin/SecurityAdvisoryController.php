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

namespace App\Controller\Admin;

use App\Controller\Controller;
use App\Entity\SecurityAdvisory;
use App\EventListener\SecurityAdvisoryUpdateListener;
use App\Security\Voter\AdminActions;
use App\SecurityAdvisory\AdvisoryBlockReason;
use Doctrine\DBAL\ArrayParameterType;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN_SECURITY_ADVISORIES')]
class SecurityAdvisoryController extends Controller
{
    public const CSRF_TOKEN_ID = 'admin_security_advisory';

    public function __construct(
        private readonly SecurityAdvisoryUpdateListener $advisoryUpdateListener,
    ) {
    }

    #[Route(path: '/admin/security-advisories/', name: 'admin_security_advisories', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $packageQuery = trim($request->query->getString('package'));
        $origin = $request->query->getString('origin');
        $automaticReasons = array_column(AdvisoryBlockReason::cases(), 'value');

        $qb = $this->getEM()->getRepository(SecurityAdvisory::class)
            ->createQueryBuilder('a')
            ->where('a.blockedReason IS NOT NULL')
            ->orderBy('a.updatedAt', \SortDirection::Descending)
            ->addOrderBy('a.id', \SortDirection::Descending);

        if ('' !== $packageQuery) {
            $qb->andWhere('a.packageName LIKE :package')->setParameter('package', '%'.addcslashes($packageQuery, '%_\\').'%');
        }
        if ('automatic' === $origin) {
            $qb->andWhere('a.blockedReason IN (:reasons)')->setParameter('reasons', $automaticReasons, ArrayParameterType::STRING);
        } elseif ('admin' === $origin) {
            $qb->andWhere('a.blockedReason NOT IN (:reasons)')->setParameter('reasons', $automaticReasons, ArrayParameterType::STRING);
        }

        $paginator = new Pagerfanta(new QueryAdapter($qb, false, false));
        $paginator->setNormalizeOutOfRangePages(true);
        $paginator->setMaxPerPage(50);
        $paginator->setCurrentPage(max(1, $request->query->getInt('page', 1)));

        return $this->render('admin/security_advisory/index.html.twig', [
            'paginator' => $paginator,
            'filters' => ['package' => $packageQuery, 'origin' => $origin],
        ]);
    }

    #[IsGranted(AdminActions::ManageSecurityAdvisories->value)]
    #[Route(path: '/admin/security-advisories/{id}/block', name: 'admin_security_advisory_block', methods: ['POST'])]
    public function block(Request $request, string $id): RedirectResponse
    {
        $advisory = $this->findAdvisory($request, $id);
        $reason = trim($request->request->getString('reason'));
        if ('' === $reason || mb_strlen($reason) > 255) {
            throw new BadRequestHttpException('A reason of at most 255 characters is required');
        }

        $advisory->block($reason);
        $this->save('Security advisory withdrawn.');

        return $this->redirectToRoute('view_advisory', ['id' => $id]);
    }

    #[IsGranted(AdminActions::ManageSecurityAdvisories->value)]
    #[Route(path: '/admin/security-advisories/{id}/unblock', name: 'admin_security_advisory_unblock', methods: ['POST'])]
    public function unblock(Request $request, string $id): RedirectResponse
    {
        $advisory = $this->findAdvisory($request, $id);
        if (!$advisory->isBlocked()) {
            $this->addFlash('warning', 'Security advisory is not blocked.');

            return $this->redirectToRoute('view_advisory', ['id' => $id]);
        }

        $automatic = $advisory->isAutomaticallyBlocked();
        $advisory->unblock();
        $this->save($automatic ? 'Security advisory unblocked. The next sync blocks it again if its source still reports broken data.' : 'Security advisory restored.');

        if ('list' === $request->request->getString('return')) {
            return $this->redirectToRoute('admin_security_advisories');
        }

        return $this->redirectToRoute('view_advisory', ['id' => $id]);
    }

    private function findAdvisory(Request $request, string $id): SecurityAdvisory
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('token'))) {
            throw new BadRequestHttpException('Invalid CSRF token');
        }

        return $this->getEM()->getRepository(SecurityAdvisory::class)->findOneBy(['packagistAdvisoryId' => $id]) ?? throw new NotFoundHttpException();
    }

    private function save(string $message): void
    {
        $this->getEM()->flush();
        $this->advisoryUpdateListener->flushChangesToPackages();
        $this->addFlash('success', $message);
    }
}
