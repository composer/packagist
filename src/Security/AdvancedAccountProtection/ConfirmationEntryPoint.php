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

namespace App\Security\AdvancedAccountProtection;

use App\Entity\User;
use App\Security\BruteForceLoginFormAuthenticator;
use App\Security\Voter\AdvancedAccountProtectionVoter;
use Symfony\Component\HttpFoundation\Exception\LogicException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Sends users whose sensitive action was refused by Advanced Account Protection to the page that
 * lets them continue, whether they signed in this session or were remembered.
 */
class ConfirmationEntryPoint implements ReAuthenticationEntryPointInterface
{
    /**
     * @param BruteForceLoginFormAuthenticator<User> $login
     */
    public function __construct(
        private UrlGeneratorInterface $urls,
        private UriSigner $uriSigner,
        private BruteForceLoginFormAuthenticator $login,
        private AdvancedAccountProtection $advancedAccountProtection,
    ) {
    }

    public function startReAuthentication(Request $request, TokenInterface $token): Response
    {
        // Symfony also asks remember-me users to sign in again for IS_AUTHENTICATED_FULLY
        if (!AdvancedAccountProtectionVoter::isSensitive($request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE))) {
            return $this->login->start($request);
        }

        $user = $token->getUser();
        if ($user instanceof User && $this->advancedAccountProtection->mustEnable($user)) {
            $target = $this->urls->generate('advanced_account_protection');
            $message = AdvancedAccountProtection::MUST_ENABLE;
        } else {
            $returnTo = $this->signedReturnPath($request);
            $target = $this->urls->generate('advanced_account_protection_confirm', $returnTo === null ? [] : ['return_to' => $returnTo]);
            $message = AdvancedAccountProtection::CONFIRMATION_REQUIRED;
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('warning', $message.($request->isMethodSafe() ? '' : ' Your change has not been applied yet.'));
        }

        // Requests from js/request.js would follow a redirect to an HTML page, so they get the target to go to instead
        if (\in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            return new JsonResponse(['status' => 'error', 'message' => $message, 'redirect' => $target], Response::HTTP_FORBIDDEN);
        }

        return new RedirectResponse($target);
    }

    /**
     * Where to continue after confirming: the page itself for a view, the page the form was on for an
     * action, as a change cannot be replayed. Without either, the confirmation page picks its default.
     */
    private function returnPath(Request $request): ?string
    {
        if ($request->isMethodSafe()) {
            return $request->getRequestUri();
        }

        // Only our own pages, or confirming would lead to wherever a cross-site form came from
        $origin = $request->getSchemeAndHttpHost();
        $referer = $request->headers->get('referer', '');

        return str_starts_with($referer, $origin.'/') ? substr($referer, \strlen($origin)) : null;
    }

    /**
     * The page reached after a confirmation is already signed, and UriSigner refuses to sign it again.
     * Anything it still refuses gets no return path.
     */
    private function signedReturnPath(Request $request): ?string
    {
        $path = $this->returnPath($request);
        if ($path === null || $this->uriSigner->check($path)) {
            return $path;
        }

        try {
            return $this->uriSigner->sign($path);
        } catch (LogicException) {
            return null;
        }
    }
}
