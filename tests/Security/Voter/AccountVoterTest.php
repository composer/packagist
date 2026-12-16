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

use App\Entity\User;
use App\Security\Voter\AccountActions;
use App\Security\Voter\AccountVoter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class AccountVoterTest extends TestCase
{
    public function testEveryActionIsGrantedOnTheOwnAccount(): void
    {
        $user = $this->user(1);

        foreach (AccountActions::cases() as $action) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->token($user), $action, $user), $action->name);
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->token($user), $action, null), $action->name);
        }
    }

    public function testNoActionIsGrantedOnAnotherAccountWithoutARole(): void
    {
        foreach (AccountActions::cases() as $action) {
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->token($this->user(1)), $action, $this->user(2)), $action->name);
        }
    }

    #[TestWith([AccountActions::DeleteAccount, 'ROLE_ADMIN'])]
    #[TestWith([AccountActions::DisableTotp, 'ROLE_DISABLE_2FA'])]
    public function testOnlyTheMatchingRoleActsOnAnotherAccount(AccountActions $action, string $role): void
    {
        $other = $this->user(2);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->token($this->user(1), [$role]), $action, $other));
        foreach (['ROLE_ADMIN', 'ROLE_DISABLE_2FA'] as $otherRole) {
            if ($otherRole !== $role) {
                self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->token($this->user(1), [$otherRole]), $action, $other));
            }
        }
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->token($this->user(1), [$role]), AccountActions::RotateApiToken, $other));
    }

    public function testNothingIsGrantedDuringTheSecondFactorChallenge(): void
    {
        $user = $this->user(1);
        $token = new TwoFactorToken($this->token($user), null, 'main', []);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($token, AccountActions::DeleteAccount, $user));
    }

    private function vote(TokenInterface $token, AccountActions $action, ?User $subject): int
    {
        $decisions = $this->createStub(AccessDecisionManagerInterface::class);
        $decisions->method('decide')->willReturnCallback(static fn (TokenInterface $token, array $roles): bool => array_diff($roles, $token->getRoleNames()) === []);

        return new AccountVoter($decisions)->vote($token, $subject, [$action->value]);
    }

    /**
     * @param list<string> $roles
     */
    private function token(User $user, array $roles = []): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', ['ROLE_USER', ...$roles]);
    }

    private function user(int $id): User
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, $id);

        return $user;
    }
}
