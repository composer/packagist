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

use App\Entity\User;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\Voter\AccountActions;
use App\Security\WebAuthn\CredentialType;
use App\Security\WebAuthn\WebAuthnManager;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class AdvancedAccountProtectionController extends Controller
{
    public function __construct(
        private AdvancedAccountProtection $advancedAccountProtection,
        private WebAuthnManager $webAuthn,
    ) {
    }

    // Accounts that already have it on keep the page and can turn it off, even without the beta role
    #[IsGranted(new Expression('is_granted("ROLE_BETA_AAP") or user.hasAdvancedAccountProtection()'), statusCode: 404)]
    #[Route('/profile/security/advanced-account-protection', name: 'advanced_account_protection', methods: ['GET'])]
    public function overview(#[CurrentUser] User $user): Response
    {
        return $this->render('user/advanced_account_protection.html.twig', [
            'user' => $user,
            'required_by' => $this->advancedAccountProtection->requiringRules($user),
            'authenticators' => $this->advancedAccountProtection->getQualifyingAuthenticators($user),
            'can_enable' => $this->advancedAccountProtection->canEnable($user),
            'can_disable' => $this->advancedAccountProtection->canDisable($user),
            'can_add_hardware_key_without_confirmation' => $this->canAddHardwareKeyWithoutConfirmation($user),
        ]);
    }

    #[IsGranted('ROLE_BETA_AAP', statusCode: 404)]
    #[IsGranted(AccountActions::EnableAdvancedAccountProtection->value)]
    #[Route('/profile/security/advanced-account-protection/enable', name: 'advanced_account_protection_enable', methods: ['POST'])]
    public function enable(Request $request, #[CurrentUser] User $user): Response
    {
        $this->checkCsrf($request, 'advanced_account_protection_enable');

        if ($this->advancedAccountProtection->canEnable($user) && !$this->advancedAccountProtection->hasRecentConfirmation($user)) {
            $this->addFlash('info', 'Confirm your identity to turn on Advanced Account Protection.');

            return $this->redirectToRoute('advanced_account_protection_confirm', [
                'return_to' => $this->uriSigner->sign($this->generateUrl('advanced_account_protection')),
            ]);
        }

        try {
            $this->advancedAccountProtection->enable($user);
        } catch (BadCredentialsException|ServiceUnavailableHttpException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('advanced_account_protection');
        }

        $this->addFlash('success', 'Advanced Account Protection is on. Your other sessions have been signed out.');

        return $this->redirectToRoute('advanced_account_protection');
    }

    #[IsGranted(new Expression('is_granted("ROLE_BETA_AAP") or user.hasAdvancedAccountProtection()'), statusCode: 404)]
    #[IsGranted(AccountActions::DisableAdvancedAccountProtection->value)]
    #[Route('/profile/security/advanced-account-protection/disable', name: 'advanced_account_protection_disable', methods: ['POST'])]
    public function disable(Request $request, #[CurrentUser] User $user): Response
    {
        $this->checkCsrf($request, 'advanced_account_protection_disable');

        try {
            $this->advancedAccountProtection->disable($user);
        } catch (BadCredentialsException|ServiceUnavailableHttpException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('advanced_account_protection');
        }

        $this->addFlash('success', 'Advanced Account Protection is off.');

        // Without the beta role, the page is gone once the protection is off
        return $this->redirectToRoute($this->isGranted('ROLE_BETA_AAP') ? 'advanced_account_protection' : 'security_overview');
    }

    // Not behind ROLE_BETA_AAP, so a protected account can always confirm
    #[Route('/profile/security/confirm', name: 'advanced_account_protection_confirm', methods: ['GET'])]
    public function confirm(Request $request, #[CurrentUser] User $user): Response
    {
        $returnUrl = $this->resolveSignedReturnUrl($request, 'advanced_account_protection');

        return $this->render('user/advanced_account_protection_confirm.html.twig', [
            'user' => $user,
            'has_authenticator' => $this->advancedAccountProtection->getQualifyingAuthenticators($user) !== [],
            'can_add_hardware_key_without_confirmation' => $this->canAddHardwareKeyWithoutConfirmation($user),
            'verification_url' => $this->generateUrl('user_webauthn_verify', ['return_to' => $returnUrl]),
        ]);
    }

    /**
     * Adding a hardware key needs a confirmation with an enrolled one. Keys that can no longer confirm
     * still count as enrolled, so without a usable key only an account that has none can add one, and
     * the others need a support reset first.
     */
    private function canAddHardwareKeyWithoutConfirmation(User $user): bool
    {
        return !$this->webAuthn->needsHardwareVerification($user, CredentialType::VerifiedHardware);
    }

    private function checkCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
