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

use App\Entity\AuditRecord;
use App\Entity\User;
use App\Entity\WebAuthnCredential;
use App\Event\SecondFactorRemovedEvent;
use App\Security\AdvancedAccountProtection\Rule\ProtectionRule;
use App\Security\SecondFactorManager;
use App\Security\SecondFactorProofStore;
use App\Security\UserNotifier;
use App\Security\Voter\AdvancedAccountProtectionVoter;
use App\Security\WebAuthn\AttestationPolicy;
use App\Security\WebAuthn\AttestationRejectedException;
use App\Security\WebAuthn\CredentialType;
use App\Security\WebAuthn\FidoMetadataUnavailableException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * Advanced Account Protection: on a protected account every sensitive action requires a recent
 * confirmation ({@see SecondFactorProofStore::RECENT_AUTHENTICATION_LIFETIME}) with an authenticator
 * the mode accepts. Which authenticators qualify is decided here and nowhere else.
 */
class AdvancedAccountProtection implements ResetInterface
{
    public const string CONFIRMATION_REQUIRED = 'Advanced Account Protection requires a recent confirmation for this action.';
    public const string MUST_ENABLE = 'Advanced Account Protection is required for your account. Turn it on to continue.';

    // With a single key, losing it means account recovery, which would make support the judge of identity.
    // Only required for turning it on: a protected account may go down to one key, but is then warned.
    public const int MINIMUM_HARDWARE_KEYS = 2;

    /**
     * Attestation results of the current request, as one page asks about the same keys several times.
     *
     * @var \WeakMap<WebAuthnCredential, bool|null>
     */
    private \WeakMap $attestations;

    /**
     * @param iterable<ProtectionRule> $rules
     */
    public function __construct(
        private Security $security,
        private SecondFactorProofStore $proofs,
        private SecondFactorManager $secondFactors,
        private EntityManagerInterface $em,
        private EventDispatcherInterface $eventDispatcher,
        private UserNotifier $notifier,
        private ClockInterface $clock,
        private AttestationPolicy $attestation,
        #[AutowireIterator(ProtectionRule::class)] private iterable $rules = [],
    ) {
        $this->attestations = new \WeakMap();
    }

    public function reset(): void
    {
        $this->attestations = new \WeakMap();
    }

    /**
     * Whether sensitive actions of the account are refused until it confirms with a qualifying authenticator.
     */
    public function requiresConfirmation(User $user): bool
    {
        return $user->hasAdvancedAccountProtection() && !$this->hasRecentConfirmation($user);
    }

    /**
     * Whether sensitive actions of the account are refused until it turns the mode on, as a rule requires it.
     */
    public function mustEnable(User $user): bool
    {
        return !$user->hasAdvancedAccountProtection() && $this->isRequired($user);
    }

    public function isRequired(User $user): bool
    {
        return $this->requiringRules($user) !== [];
    }

    /**
     * @return list<ProtectionRule>
     */
    public function requiringRules(User $user): array
    {
        $rules = [];
        foreach ($this->rules as $rule) {
            if ($rule->requiresProtection($user)) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * For showing an action: also true when only a recent confirmation, or turning the mode on, is
     * missing, so the action stays on the page and following it leads there. Authorize the action
     * itself with isGranted().
     */
    #[AsTwigFunction(name: 'is_granted_or_confirmable')]
    public function isGrantedOrConfirmable(\BackedEnum|string $attribute, mixed $subject = null): bool
    {
        if ($attribute instanceof \BackedEnum) {
            $attribute = $attribute->value;
        }

        $decision = new AccessDecision();
        if ($this->security->isGranted($attribute, $subject, $decision)) {
            return true;
        }

        // This veto comes from the last voter and the unanimous strategy stops at the first denial, so
        // when it is there every other voter has voted without denying. If one of them granted the
        // action, a confirmation is all that is missing.
        return AdvancedAccountProtectionVoter::vetoed($decision)
            && array_any($decision->votes, static fn (Vote $vote): bool => $vote->result === VoterInterface::ACCESS_GRANTED);
    }

    /**
     * The authenticators that satisfy the mode. For now, only verified hardware security keys that
     * current FIDO metadata does not reject.
     *
     * @return list<WebAuthnCredential>
     */
    #[AsTwigFunction(name: 'advanced_account_protection_authenticators')]
    public function getQualifyingAuthenticators(User $user): array
    {
        return array_values(array_filter($user->getWebAuthnCredentials(), fn (WebAuthnCredential $key): bool => $this->canConfirm($key) !== false));
    }

    public function hasRecentConfirmation(User $user): bool
    {
        // Only verified hardware keys record this proof, see SecondFactorProofStore::recordWebAuthn()
        return $this->proofs->hasRecentProof($user, SecondFactorProofStore::HARDWARE_KEY);
    }

    public function canEnable(User $user): bool
    {
        return !$user->hasAdvancedAccountProtection() && \count($this->getQualifyingAuthenticators($user)) >= self::MINIMUM_HARDWARE_KEYS;
    }

    public function canDisable(User $user): bool
    {
        return $user->hasAdvancedAccountProtection() && !$this->isRequired($user);
    }

    /**
     * Whether removing the credential would leave a protected account without another key that can
     * confirm right now.
     */
    public function isLastQualifyingAuthenticator(WebAuthnCredential $credential): bool
    {
        $user = $credential->user;

        return $user->hasAdvancedAccountProtection()
            && $this->canConfirm($credential) !== false
            && !array_any($user->getWebAuthnCredentials(), fn (WebAuthnCredential $key): bool => $key !== $credential && $this->canConfirm($key) === true);
    }

    /**
     * Turns the mode on. Removes the authenticator app and backup code, and signs out all other
     * sessions, which also forgets trusted devices and the current session's second-factor proofs.
     */
    public function enable(User $user): void
    {
        $totpRemoved = $this->secondFactors->withAccountLock($user, function () use ($user): bool {
            if ($user->hasAdvancedAccountProtection()) {
                throw new BadCredentialsException('Advanced Account Protection is already turned on.');
            }
            if (\count($this->getQualifyingAuthenticators($user)) < self::MINIMUM_HARDWARE_KEYS) {
                throw new BadCredentialsException('Advanced Account Protection requires at least two verified hardware security keys.');
            }
            // Turning it on removes the other second factors, so the keys must verify now, not just possibly
            if (\count(array_filter($user->getWebAuthnCredentials(), fn (WebAuthnCredential $key): bool => $this->canConfirm($key) === true)) < self::MINIMUM_HARDWARE_KEYS) {
                throw new BadCredentialsException('Hardware security key verification is temporarily unavailable. Try again later.');
            }
            if (!$this->hasRecentConfirmation($user)) {
                throw new BadCredentialsException('Confirm your identity before turning on Advanced Account Protection.');
            }

            return $this->em->wrapInTransaction(function () use ($user): bool {
                $totpRemoved = $user->isTotpAuthenticationEnabled();
                if ($totpRemoved) {
                    $user->setTotpSecret(null);
                    $this->eventDispatcher->dispatch(new SecondFactorRemovedEvent($user));
                    $this->em->persist(AuditRecord::totpAuthenticationDeactivated($user, $user, 'Advanced Account Protection turned on'));
                }

                $user->invalidateAllBackupCodes();
                $user->enableAdvancedAccountProtection($this->clock->now());
                $user->invalidateAllSessions();
                $this->em->persist(AuditRecord::advancedAccountProtectionEnabled($user));
                $this->em->flush();

                return $totpRemoved;
            });
        });

        $this->notifier->notifyChange(
            $user->getEmail(),
            reason: 'Advanced Account Protection was turned on. Sensitive actions now require a recent confirmation.'
                .($totpRemoved ? ' Your authenticator app and backup code were removed.' : ' Your backup code was removed.'),
            subject: 'Advanced Account Protection turned on for your Packagist.org account',
            username: $user->getUsername(),
        );
    }

    public function disable(User $user): void
    {
        $this->secondFactors->withAccountLock($user, function () use ($user): void {
            if (!$user->hasAdvancedAccountProtection()) {
                throw new BadCredentialsException('Advanced Account Protection is already turned off.');
            }
            if ($this->isRequired($user)) {
                throw new BadCredentialsException('Advanced Account Protection is required for your account and cannot be turned off.');
            }
            if (!$this->hasRecentConfirmation($user)) {
                throw new BadCredentialsException('Confirm your identity before turning off Advanced Account Protection.');
            }

            $user->disableAdvancedAccountProtection();
            $this->em->persist(AuditRecord::advancedAccountProtectionDisabled($user));
            $this->em->flush();
        });

        $this->notifier->notifyChange(
            $user->getEmail(),
            reason: 'Advanced Account Protection was turned off. If you did not do this, contact support immediately.',
            subject: 'Advanced Account Protection turned off for your Packagist.org account',
            username: $user->getUsername(),
        );
    }

    /**
     * Confirming with a key checks its attestation against current FIDO metadata again, see
     * WebAuthnManager::authenticate(). Null while that metadata is unavailable.
     */
    private function canConfirm(WebAuthnCredential $key): ?bool
    {
        if ($key->credentialType !== CredentialType::VerifiedHardware || $key->disabledAt !== null) {
            return false;
        }

        if ($this->attestations->offsetExists($key)) {
            return $this->attestations[$key];
        }

        try {
            $this->attestation->verify($key->toCredentialRecord(), $key->credentialType->credentialRequirements(), $key->credentialType->authenticatorRequirements());
            $confirms = true;
        } catch (AttestationRejectedException) {
            $confirms = false;
        } catch (FidoMetadataUnavailableException) {
            $confirms = null;
        }

        return $this->attestations[$key] = $confirms;
    }
}
