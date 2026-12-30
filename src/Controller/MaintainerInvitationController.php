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

use App\Entity\MaintainerInvitation;
use App\Entity\MaintainerInvitationRepository;
use App\Entity\Package;
use App\Entity\User;
use App\Model\MaintainerChangeException;
use App\Model\PackageManager;
use App\Security\Voter\AccountActions;
use App\Security\Voter\PackageActions;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class MaintainerInvitationController extends Controller
{
    public function __construct(
        private readonly MaintainerInvitationRepository $invitationRepo,
        private readonly PackageManager $packageManager,
    ) {
    }

    #[Route(path: '/packages/{name:package}/maintainer-invitation', name: 'maintainer_invitation_show', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['GET'])]
    public function show(#[MapEntity] Package $package, #[CurrentUser] User $user): Response
    {
        $invitation = $this->invitationRepo->findOneByPackageAndUser($package, $user);

        return $this->render('package/maintainer_invitation.html.twig', [
            'package' => $package,
            'invitation' => $invitation?->isAcceptable() ? $invitation : null,
            'expired' => $invitation?->isExpired() ?? false,
            'invalid' => $invitation !== null && !$invitation->hasValidInviter(),
            'isMaintainer' => $package->isMaintainer($user),
        ]);
    }

    #[IsGranted(AccountActions::AcceptMaintainerInvitation->value)]
    #[Route(path: '/packages/{name:package}/maintainer-invitation/accept', name: 'maintainer_invitation_accept', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['POST'])]
    public function accept(Request $request, #[MapEntity] Package $package, #[CurrentUser] User $user): RedirectResponse
    {
        $invitation = $this->findSubmittedInvitation($request, $package, $user);
        if ($invitation === null) {
            return $this->redirectToRoute('maintainer_invitation_show', ['name' => $package->getName()]);
        }

        try {
            $this->packageManager->acceptMaintainerInvitation($invitation);
            $this->getEM()->flush();
        } catch (MaintainerChangeException $e) {
            $this->addFlash('error', $e->getMessage().'.');

            return $this->redirectToRoute('maintainer_invitation_show', ['name' => $package->getName()]);
        }

        $this->addFlash('success', 'You are now a maintainer of '.$package->getName().'.');

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    /**
     * Accepts the invitations selected on the profile page, for example after a bulk transfer.
     * If one invitation fails, the others are still accepted.
     */
    #[IsGranted(AccountActions::AcceptMaintainerInvitation->value)]
    #[Route(path: '/profile/maintainer-invitations/accept', name: 'maintainer_invitations_accept', methods: ['POST'])]
    public function acceptSelected(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('maintainer_invitation', $request->request->getString('token'))) {
            $this->addFlash('error', 'Invalid form submission, please try again.');

            return $this->redirectToRoute('my_profile');
        }

        $selectedIds = array_map('intval', $request->request->all('invitations'));
        // Only the user's own open invitations are looked up, so other IDs in the request do nothing.
        $invitations = array_filter(
            $this->invitationRepo->findActiveByUser($user),
            static fn (MaintainerInvitation $invitation) => \in_array($invitation->id, $selectedIds, true),
        );
        if (!$invitations) {
            $this->addFlash('error', 'Select at least one invitation to accept.');

            return $this->redirectToRoute('my_profile');
        }

        $accepted = [];
        foreach ($invitations as $invitation) {
            $packageName = $invitation->package->getName();
            try {
                $this->packageManager->acceptMaintainerInvitation($invitation);
                $accepted[] = $packageName;
            } catch (MaintainerChangeException $e) {
                $this->addFlash('error', $packageName.': '.$e->getMessage().'.');
            }
        }
        $this->getEM()->flush();

        if ($accepted) {
            $this->addFlash('success', 'You are now a maintainer of '.implode(', ', $accepted).'.');
        }

        return $this->redirectToRoute('my_profile');
    }

    #[IsGranted(AccountActions::DeclineMaintainerInvitation->value)]
    #[Route(path: '/packages/{name:package}/maintainer-invitation/decline', name: 'maintainer_invitation_decline', requirements: ['name' => Package::PACKAGE_NAME_REGEX], methods: ['POST'])]
    public function decline(Request $request, #[MapEntity] Package $package, #[CurrentUser] User $user): RedirectResponse
    {
        $invitation = $this->findSubmittedInvitation($request, $package, $user);
        if ($invitation === null) {
            return $this->redirectToRoute('maintainer_invitation_show', ['name' => $package->getName()]);
        }

        $this->packageManager->declineMaintainerInvitation($invitation);
        $this->getEM()->flush();
        $this->addFlash('success', 'You have declined the invitation to maintain '.$package->getName().'.');

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    #[Route(path: '/packages/{name:package}/maintainer-invitations/{invitation}/cancel', name: 'maintainer_invitation_cancel', requirements: ['name' => Package::PACKAGE_NAME_REGEX, 'invitation' => '\d+'], methods: ['POST'])]
    public function cancel(Request $request, #[MapEntity] Package $package, #[MapEntity(id: 'invitation')] MaintainerInvitation $invitation, #[CurrentUser] User $user): RedirectResponse
    {
        $this->denyAccessUnlessGranted(PackageActions::RemoveMaintainer->value, $package);
        if ($invitation->package->getId() !== $package->getId()) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid('cancel_maintainer_invitation', $request->request->getString('token'))) {
            $this->packageManager->cancelMaintainerInvitation($invitation, $user);
            $this->getEM()->flush();
            $this->addFlash('success', 'The invitation for '.$invitation->user->getUsername().' has been cancelled.');
        } else {
            $this->addFlash('error', 'Invalid form submission, please try again.');
        }

        return $this->redirectToRoute('view_package', ['name' => $package->getName()]);
    }

    /**
     * Returns the current user's invitation for the package when the CSRF token is valid and the
     * invitation can still be accepted. Otherwise adds an error message and returns null.
     */
    private function findSubmittedInvitation(Request $request, Package $package, User $user): ?MaintainerInvitation
    {
        if (!$this->isCsrfTokenValid('maintainer_invitation', $request->request->getString('token'))) {
            $this->addFlash('error', 'Invalid form submission, please try again.');

            return null;
        }

        $invitation = $this->invitationRepo->findOneByPackageAndUser($package, $user);
        if (!$invitation?->isAcceptable()) {
            $this->addFlash('error', 'You have no open invitation to maintain '.$package->getName().'.');

            return null;
        }

        return $invitation;
    }
}
