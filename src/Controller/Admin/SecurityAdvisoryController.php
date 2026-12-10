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
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_SECURITY_ADVISORY_ADMIN')]
class SecurityAdvisoryController extends Controller
{
    public const CSRF_TOKEN_ID = 'admin_security_advisory';

    public function __construct(
        private readonly SecurityAdvisoryUpdateListener $advisoryUpdateListener,
    ) {
    }

    #[Route(path: '/admin/security-advisories/{id}/block', name: 'admin_security_advisory_block', methods: ['POST'])]
    public function block(Request $request, string $id): RedirectResponse
    {
        $advisory = $this->findAdvisory($request, $id);
        $reason = trim($request->request->getString('reason'));
        if ('' === $reason || mb_strlen($reason) > 255) {
            throw new BadRequestHttpException('A reason of at most 255 characters is required');
        }

        $advisory->block($reason);
        $this->save('Security advisory blocked.');

        return $this->redirectToRoute('view_advisory', ['id' => $id]);
    }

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
        $this->save('Security advisory unblocked.'.($automatic ? ' The next sync blocks it again if its source still reports broken data.' : ''));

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
