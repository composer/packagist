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

namespace App\Tests\Security\AdvancedAccountProtection;

use App\Entity\User;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\AdvancedAccountProtection\ConfirmationEntryPoint;
use App\Security\BruteForceLoginFormAuthenticator;
use App\Security\Voter\AccountActions;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class ConfirmationEntryPointTest extends TestCase
{
    public function testSensitiveActionsGoToTheConfirmation(): void
    {
        $response = $this->entryPoint()->startReAuthentication($this->request(AccountActions::RotateApiToken->value), $this->token());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/profile/security/confirm', $response->getTargetUrl());
    }

    public function testSensitiveActionsOfAccountsThatMustTurnItOnGoToItsPage(): void
    {
        $response = $this->entryPoint(mustEnable: true)->startReAuthentication($this->request(AccountActions::RotateApiToken->value), $this->token());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/profile/security/advanced-account-protection', $response->getTargetUrl());
    }

    #[TestWith(['IS_AUTHENTICATED_FULLY'])]
    #[TestWith([AccountActions::ConfirmIdentity->value])]
    public function testOtherReAuthenticationsGoToTheLoginForm(string $attribute): void
    {
        $response = $this->entryPoint()->startReAuthentication($this->request($attribute), $this->token());

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/login/', $response->getTargetUrl());
    }

    private function entryPoint(bool $mustEnable = false): ConfirmationEntryPoint
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route): string => match ($route) {
            'advanced_account_protection' => '/profile/security/advanced-account-protection',
            'advanced_account_protection_confirm' => '/profile/security/confirm',
        });
        $login = $this->createStub(BruteForceLoginFormAuthenticator::class);
        $login->method('start')->willReturn(new RedirectResponse('/login/'));

        $advancedAccountProtection = $this->createStub(AdvancedAccountProtection::class);
        $advancedAccountProtection->method('mustEnable')->willReturn($mustEnable);

        return new ConfirmationEntryPoint($urls, new UriSigner('secret'), $login, $advancedAccountProtection);
    }

    private function request(string $attribute): Request
    {
        // Without a referer, a change gets no return path
        $request = Request::create('/profile/token/rotate', 'POST');
        $request->attributes->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, $attribute);

        return $request;
    }

    private function token(): RememberMeToken
    {
        return new RememberMeToken(new User(), 'main');
    }
}
