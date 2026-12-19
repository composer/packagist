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

namespace App\Tests\Security\Voter;

use App\Entity\Organization;
use App\Entity\Package;
use App\Entity\User;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\Api\ApiToken;
use App\Security\Api\ApiType;
use App\Security\Voter\AccountActions;
use App\Security\Voter\AdminActions;
use App\Security\Voter\AdvancedAccountProtectionVoter;
use App\Security\Voter\OrganizationActions;
use App\Security\Voter\PackageActions;
use App\Security\Voter\SecondFactorVoter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Strategy\UnanimousStrategy;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class AdvancedAccountProtectionVoterTest extends TestCase
{
    private User $user;
    private bool $requiresConfirmation = true;
    private bool $mustEnable = false;

    protected function setUp(): void
    {
        $this->user = new User();
    }

    public function testSensitiveActionsAreVetoedUntilTheAccountConfirms(): void
    {
        $vote = new Vote();
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote($this->token(), new Package(), [PackageActions::Edit->value], $vote));
        self::assertSame([AdvancedAccountProtection::CONFIRMATION_REQUIRED], $vote->reasons);
        self::assertSame(PackageActions::Edit->value, $vote->reAuthenticationAttribute);
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote($this->token(), null, [AccountActions::RotateApiToken->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote($this->token(), null, [AdminActions::FreezeUser->value]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote($this->token(), $this->organization(), [OrganizationActions::Leave->value]));
    }

    public function testTheVetoOverridesTheOwningVoterUnderTheUnanimousStrategy(): void
    {
        $manager = new AccessDecisionManager([$this->grantingVoter(), $this->voter()], new UnanimousStrategy());
        self::assertFalse($manager->decide($this->token(), [AccountActions::RotateApiToken->value], null, $decision = new AccessDecision()));
        self::assertStringContainsString(AdvancedAccountProtection::CONFIRMATION_REQUIRED, $decision->getMessage());
        self::assertTrue(AdvancedAccountProtectionVoter::vetoed($decision));

        $this->requiresConfirmation = false;
        $manager = new AccessDecisionManager([$this->grantingVoter(), $this->voter()], new UnanimousStrategy());
        self::assertTrue($manager->decide($this->token(), [AccountActions::RotateApiToken->value], null, $decision = new AccessDecision()));
        self::assertFalse(AdvancedAccountProtectionVoter::vetoed($decision));
    }

    #[TestWith(['ROLE_USER'])]
    #[TestWith(['ROLE_ADMIN'])]
    #[TestWith(['IS_AUTHENTICATED_FULLY'])]
    #[TestWith([SecondFactorVoter::IS_AUTHENTICATED_HARDWARE_KEY_RECENTLY])]
    public function testRolesAndAuthenticationAttributesAreNeverVetoed(string $attribute): void
    {
        self::assertFalse($this->voter()->supportsAttribute($attribute));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [$attribute]));
    }

    public function testActionsMarkedNotSensitiveAreNotVetoed(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), new Package(), [PackageActions::Update->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), $this->organization(), [OrganizationActions::ViewMembers->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [AccountActions::ConfirmIdentity->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [AccountActions::EnableAdvancedAccountProtection->value]));
    }

    public function testActionsNotSensitiveUnlessMustEnableAreOnlyVetoedUntilTheModeIsOn(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [AccountActions::SubmitSupportRequest->value]));

        $this->mustEnable = true;
        $vote = new Vote();
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote($this->token(), null, [AccountActions::SubmitSupportRequest->value], $vote));
        self::assertSame([AdvancedAccountProtection::MUST_ENABLE], $vote->reasons);
        self::assertSame(AccountActions::SubmitSupportRequest->value, $vote->reAuthenticationAttribute);
        // Plain NotSensitive actions stay reachable, as turning the mode on goes through them
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [AccountActions::EnableAdvancedAccountProtection->value]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($this->token(), null, [AdminActions::WriteSupportMessages->value]));
    }

    public function testActionValuesAreUniqueAndPrefixedByTheirEnum(): void
    {
        $seen = [];
        foreach (AdvancedAccountProtectionVoter::ACTION_ENUMS as $enum) {
            $prefix = strtolower(substr(new \ReflectionClass($enum)->getShortName(), 0, -\strlen('Actions'))).'_';
            foreach ($enum::cases() as $case) {
                self::assertStringStartsWith($prefix, $case->value);
                self::assertArrayNotHasKey($case->value, $seen, \sprintf('"%s" is used by %s and %s', $case->value, $seen[$case->value] ?? '', $enum));
                $seen[$case->value] = $enum;
            }
        }
    }

    public function testApiTokensTwoFactorChallengesAndAnonymousRequestsAreNotAffected(): void
    {
        foreach ([new ApiToken($this->user, ApiType::Unsafe), new TwoFactorToken($this->token(), null, 'main', ['webauthn']), new NullToken()] as $token) {
            self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote($token, new Package(), [PackageActions::Edit->value]));
        }
    }

    public function testEveryActionEnumIsRegistered(): void
    {
        $registered = AdvancedAccountProtectionVoter::ACTION_ENUMS;
        sort($registered);
        $found = array_map(static fn (string $file): string => 'App\\Security\\Voter\\'.basename($file, '.php'), glob(__DIR__.'/../../../src/Security/Voter/*Actions.php') ?: []);
        sort($found);

        self::assertSame($found, $registered);
    }

    private function organization(): Organization
    {
        return new \ReflectionClass(Organization::class)->newInstanceWithoutConstructor();
    }

    private function voter(): AdvancedAccountProtectionVoter
    {
        $advancedAccountProtection = $this->createStub(AdvancedAccountProtection::class);
        $advancedAccountProtection->method('requiresConfirmation')->willReturn($this->requiresConfirmation);
        $advancedAccountProtection->method('mustEnable')->willReturn($this->mustEnable);

        return new AdvancedAccountProtectionVoter($advancedAccountProtection);
    }

    private function token(): TokenInterface
    {
        return new UsernamePasswordToken($this->user, 'main', ['ROLE_USER']);
    }

    private function grantingVoter(): VoterInterface
    {
        return new class extends Voter {
            protected function supports(string $attribute, mixed $subject): bool
            {
                return true;
            }

            protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
            {
                return true;
            }
        };
    }
}
