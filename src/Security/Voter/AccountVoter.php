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

namespace App\Security\Voter;

use App\Entity\User;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/** @extends Voter<value-of<AccountActions>, User|null> */
class AccountVoter extends Voter
{
    public function __construct(private AccessDecisionManagerInterface $accessDecisionManager)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return AccountActions::tryFrom($attribute) !== null && ($subject === null || $subject instanceof User);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $token instanceof TwoFactorTokenInterface || !$this->accessDecisionManager->decide($token, ['ROLE_USER'])) {
            return false;
        }

        if ($subject === null || $subject->getId() === $user->getId()) {
            return true;
        }

        return match (AccountActions::from($attribute)) {
            AccountActions::DeleteAccount => $this->accessDecisionManager->decide($token, ['ROLE_ADMIN']),
            AccountActions::DisableTotp => $this->accessDecisionManager->decide($token, ['ROLE_DISABLE_2FA']),
            default => false,
        };
    }
}
