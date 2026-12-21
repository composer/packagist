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
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\AdvancedAccountProtection\NotSensitive;
use App\Security\Api\ApiToken;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Security\Core\Authentication\Token\OfflineTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * Vetoes sensitive actions of an account that has Advanced Account Protection on and no recent
 * confirmation with a qualifying authenticator.
 *
 * Every case of the action enums below is a sensitive action unless it is marked with {@see NotSensitive}.
 *
 * It never grants, and never votes on roles. The access decision strategy is unanimous, so its
 * denial overrides the grant of the voter that owns the action. It runs last, so an action the
 * user may not perform at all is reported as such rather than as a missing confirmation.
 */
#[AsTaggedItem(priority: -1000)]
class AdvancedAccountProtectionVoter implements CacheableVoterInterface
{
    /** @var list<class-string<\BackedEnum>> */
    public const array ACTION_ENUMS = [
        AccountActions::class,
        AdminActions::class,
        OrganizationActions::class,
        PackageActions::class,
    ];

    public function __construct(private AdvancedAccountProtection $advancedAccountProtection)
    {
    }

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $user = $token->getUser();

        // API token requests are not affected, and the 2FA challenge comes before any proof is possible
        if (!$user instanceof User || $token instanceof ApiToken || $token instanceof TwoFactorTokenInterface || $token instanceof OfflineTokenInterface) {
            return self::ACCESS_ABSTAIN;
        }

        $sensitive = array_find($attributes, self::isSensitive(...));
        if (!\is_string($sensitive)) {
            $mustEnable = array_find($attributes, self::isRefusedUntilEnabled(...));
            if (\is_string($mustEnable) && $this->advancedAccountProtection->mustEnable($user)) {
                $vote?->addReason(AdvancedAccountProtection::MUST_ENABLE);
                $vote?->requestReAuthentication($mustEnable);

                return self::ACCESS_DENIED;
            }

            return self::ACCESS_ABSTAIN;
        }

        if ($this->advancedAccountProtection->requiresConfirmation($user)) {
            $vote?->addReason(AdvancedAccountProtection::CONFIRMATION_REQUIRED);
            // Without it, the firewall sends remember-me users to the login form instead of the confirmation
            $vote?->requestReAuthentication($sensitive);

            return self::ACCESS_DENIED;
        }

        if ($this->advancedAccountProtection->mustEnable($user)) {
            $vote?->addReason(AdvancedAccountProtection::MUST_ENABLE);
            $vote?->requestReAuthentication($sensitive);

            return self::ACCESS_DENIED;
        }

        return self::ACCESS_ABSTAIN;
    }

    /**
     * Whether this voter refused the decision, i.e. a recent confirmation would let it through
     * unless another voter refused too.
     */
    public static function vetoed(?AccessDecision $decision): bool
    {
        return array_any($decision->votes ?? [], static fn (Vote $vote): bool => $vote->voter === self::class && $vote->result === self::ACCESS_DENIED);
    }

    public static function isSensitive(mixed $attribute): bool
    {
        if (!\is_string($attribute)) {
            return false;
        }

        static $sensitive = [];

        return $sensitive[$attribute] ??= array_any(self::ACTION_ENUMS, static fn (string $enum): bool => ($case = $enum::tryFrom($attribute)) !== null
            && new \ReflectionEnumBackedCase($enum, $case->name)->getAttributes(NotSensitive::class) === []);
    }

    private static function isRefusedUntilEnabled(mixed $attribute): bool
    {
        if (!\is_string($attribute)) {
            return false;
        }

        foreach (self::ACTION_ENUMS as $enum) {
            if (null !== $case = $enum::tryFrom($attribute)) {
                $marker = new \ReflectionEnumBackedCase($enum, $case->name)->getAttributes(NotSensitive::class)[0] ?? null;

                return $marker?->newInstance()->unlessMustEnable ?? false;
            }
        }

        return false;
    }

    public static function isAction(string $attribute): bool
    {
        return array_any(self::ACTION_ENUMS, static fn (string $enum): bool => $enum::tryFrom($attribute) !== null);
    }

    public function supportsAttribute(string $attribute): bool
    {
        return self::isAction($attribute);
    }

    public function supportsType(string $subjectType): bool
    {
        return true;
    }
}
