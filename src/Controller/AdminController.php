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

use App\Log\Display\AuditLogDisplayFactory;
use App\Entity\AuditRecordRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class AdminController extends Controller
{
    /**
     * Roles that grant access to the /admin/ section. Any one of them is sufficient, so the
     * fine-grained admins (filter-list, disable-packages, disable-users, orgs, auditor, edit-packages,
     * disable-2fa) can reach the section too. ROLE_ADMIN is covered transitively but listed for
     * clarity. Also used by App\Menu\MenuBuilder to decide whether to show the Admin menu entries.
     *
     * ROLE_EDIT_PACKAGES and ROLE_DISABLE_2FA are here because the support queue routes each request
     * type to the role that can action it; without them a delegated package or 2FA moderator could
     * not reach their own queue. Neither exposes anything new on the dashboard: both already grant
     * their capability outside /admin/, and the moderation feed is shown to ROLE_AUDITOR only.
     *
     * @var list<string>
     */
    public const array ADMIN_ROLES = ['ROLE_ADMIN', 'ROLE_ADMIN_FILTER_LISTS', 'ROLE_ADMIN_SECURITY_ADVISORIES', 'ROLE_DISABLE_PACKAGES', 'ROLE_DISABLE_USERS', 'ROLE_ADMIN_ORGS', 'ROLE_AUDITOR', 'ROLE_EDIT_PACKAGES', 'ROLE_DISABLE_2FA', 'ROLE_DELETE_PACKAGES'];

    #[Route(path: '/admin/', name: 'admin_index', methods: ['GET'])]
    public function index(AuditRecordRepository $auditRecordRepository, AuditLogDisplayFactory $displayFactory): Response
    {
        $this->denyAccessUnlessAdmin();

        // The moderation feed is based on audit_log, so it has the same access rule as /admin/audit-log.
        $recentModerationActivity = $this->isGranted('ROLE_AUDITOR')
            ? $displayFactory->build($auditRecordRepository->getRecentAdminModeration(20))
            : null;

        return $this->render('admin/index.html.twig', [
            'recentModerationActivity' => $recentModerationActivity,
        ]);
    }

    private function denyAccessUnlessAdmin(): void
    {
        foreach (self::ADMIN_ROLES as $role) {
            if ($this->isGranted($role)) {
                return;
            }
        }

        throw $this->createAccessDeniedException();
    }
}
