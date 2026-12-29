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

namespace App\Security\WebAuthn;

use App\Entity\AuditRecord;
use App\Entity\User;
use App\Entity\WebAuthnCredential;
use App\Event\SecondFactorRemovedEvent;
use App\Event\SecondFactorsResetEvent;
use App\Log\AuditLogEventType;
use App\Security\AdvancedAccountProtection\AdvancedAccountProtection;
use App\Security\SecondFactorManager;
use App\Security\SecondFactorProofStore;
use App\Security\UserNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\Bundle\Security\Storage\Item;
use Webauthn\Bundle\Service\PublicKeyCredentialCreationOptionsFactory;
use Webauthn\Bundle\Service\PublicKeyCredentialRequestOptionsFactory;
use Webauthn\CredentialRecord;
use Webauthn\Exception\CertificateRevocationListException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialUserEntity;

class WebAuthnManager
{
    public function __construct(
        private readonly AuthenticatorAttestationResponseValidator $registrationValidator,
        private readonly AuthenticatorAssertionResponseValidator $assertionValidator,
        private PublicKeyCredentialCreationOptionsFactory $creationOptions,
        private PublicKeyCredentialRequestOptionsFactory $requestOptions,
        private ExpiringOptionsStorage $optionsStorage,
        private readonly SerializerInterface $serializer,
        private EntityManagerInterface $em,
        private UserNotifier $notifier,
        private EventDispatcherInterface $eventDispatcher,
        private SecondFactorManager $secondFactors,
        private AttestationPolicy $attestation,
        private SecondFactorProofStore $proofs,
        private AdvancedAccountProtection $advancedAccountProtection,
        #[Autowire('%env(WEBAUTHN_RP_ID)%')] private readonly string $rpId,
    ) {
    }

    public function needsHardwareVerification(User $user, CredentialType $type): bool
    {
        if ($this->proofs->hasRecentProof($user, SecondFactorProofStore::HARDWARE_KEY)) {
            return false;
        }

        // Under Advanced Account Protection, every passkey change needs it, unless no key can provide it
        if ($user->hasAdvancedAccountProtection() && $this->advancedAccountProtection->getQualifyingAuthenticators($user) !== []) {
            return true;
        }

        return $type === CredentialType::VerifiedHardware && $user->hasVerifiedHardwareKey();
    }

    private function requireHardwareVerification(User $user, CredentialType $type): void
    {
        if ($this->needsHardwareVerification($user, $type)) {
            throw new AccessDeniedHttpException('Confirm with an enrolled verified hardware key to change your verified hardware keys.');
        }
    }

    public function startRegistration(User $user, string $name, CredentialType $credentialType = CredentialType::Regular): string
    {
        $this->requireHardwareVerification($user, $credentialType);
        WebAuthnCredential::normalizeName($name);
        $options = $this->registrationOptions($user, $credentialType);
        $this->optionsStorage->store(Item::create($options, $options->user), $credentialType);

        return $this->serializer->serialize($options, 'json');
    }

    public function register(User $user, string $response, string $name): ?string
    {
        $name = WebAuthnCredential::normalizeName($name);
        $credential = $this->registrationCredential($user, $response);

        $backupCode = $this->secondFactors->withAccountLock($user, function () use ($user, $credential, $name): ?string {
            $this->requireHardwareVerification($user, $credential->credentialType);

            if ($this->em->find(WebAuthnCredential::class, $credential->id) !== null) {
                throw new BadCredentialsException('webauthn.error.already_registered');
            }

            $credential->rename($name);
            $code = $user->hasSecondFactorAuthenticationEnabled() ? null : $this->secondFactors->generateBackupCode($user);
            $user->addWebAuthnCredential($credential);
            $this->em->persist($credential);
            $this->persistChange($credential, AuditLogEventType::WebAuthnCredentialAdded);

            return $code;
        });

        $this->notifyChange($credential, 'added');

        return $backupCode;
    }

    public function startAuthentication(User $user, bool $hardwareOnly = false): string
    {
        $credentials = $user->getWebAuthnCredentials();

        if ($credentials === []) {
            throw new BadCredentialsException('webauthn.error.no_credential');
        }

        $available = array_filter($credentials, static fn (WebAuthnCredential $credential): bool => $credential->disabledAt === null
            && (!$hardwareOnly || $credential->credentialType === CredentialType::VerifiedHardware));

        if ($available === []) {
            if ($hardwareOnly) {
                throw new BadCredentialsException('webauthn.error.no_usable_hardware_key');
            }

            throw $this->untrustedCredentialException($user);
        }

        $options = $this->requestOptions->create('packagist', $this->descriptors(array_values($available)));
        $this->optionsStorage->store(Item::create($options, null));

        return $this->serializer->serialize($options, 'json');
    }

    public function authenticate(User $user, string $response): WebAuthnCredential
    {
        return $this->secondFactors->withAccountLock($user, function () use ($user, $response): WebAuthnCredential {
            try {
                $assertion = $this->decodeCredential($response);
                $options = $this->optionsStorage->get($assertion->response->clientDataJSON->challenge)->getPublicKeyCredentialOptions();

                if (!$options instanceof PublicKeyCredentialRequestOptions) {
                    throw new \UnexpectedValueException('Expected assertion options.');
                }

                $credential = $user->findWebAuthnCredential(hash('sha256', $assertion->rawId))
                    ?? throw new BadCredentialsException('Unknown credential.');
                $this->em->refresh($credential);

                if ($credential->revokedAt !== null || $credential->disabledAt !== null) {
                    throw new BadCredentialsException('Unknown credential.');
                }

                $record = $this->validateAssertion($credential, $assertion, $options);
            } catch (ExpiredWebAuthnChallengeException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new BadCredentialsException('webauthn.error.invalid_assertion', previous: $e);
            }

            $this->verifyCurrentAttestation($credential, $record);
            $credential->recordAuthentication($record);
            $this->em->flush();

            return $credential;
        });
    }

    public function rename(WebAuthnCredential $credential, string $name): void
    {
        $this->secondFactors->withAccountLock($credential->user, function () use ($credential, $name): void {
            $this->em->refresh($credential);

            if ($credential->revokedAt !== null) {
                throw new BadCredentialsException('This passkey or security key has already been removed.');
            }

            $previousName = $credential->name;
            $credential->rename($name);

            if ($credential->name === $previousName) {
                return;
            }

            $this->persistChange($credential, AuditLogEventType::WebAuthnCredentialRenamed, $previousName);
        });
    }

    public function revoke(WebAuthnCredential $credential): void
    {
        $this->secondFactors->withAccountLock($credential->user, function () use ($credential): void {
            $this->requireHardwareVerification($credential->user, $credential->credentialType);
            $this->em->refresh($credential);
            // The account's keys may have changed before the lock was taken
            $this->em->refresh($credential->user);

            if ($this->advancedAccountProtection->isLastQualifyingAuthenticator($credential)) {
                throw new BadCredentialsException('You cannot remove this key while Advanced Account Protection is on, as no other hardware security key on your account can confirm right now.');
            }

            $this->stageRevocation($credential);
            $this->persistChange($credential, AuditLogEventType::WebAuthnCredentialDeleted);
        });

        $this->notifyChange($credential, 'removed');
    }

    #[AsEventListener(priority: 10)]
    public function onSecondFactorsReset(SecondFactorsResetEvent $event): void
    {
        foreach ($event->user->getWebAuthnCredentials() as $credential) {
            $this->stageRevocation($credential);
            $this->em->persist(AuditRecord::webAuthnCredentialChanged($credential, AuditLogEventType::WebAuthnCredentialDeleted, $event->actor));
        }
    }

    private function stageRevocation(WebAuthnCredential $credential): void
    {
        $credential->revoke();
        $credential->user->invalidateAllSessions();
        $this->eventDispatcher->dispatch(new SecondFactorRemovedEvent($credential->user));
    }

    private function verifyCurrentAttestation(WebAuthnCredential $credential, CredentialRecord $record): void
    {
        $type = $credential->credentialType;

        if (!$type->requiresAttestation()) {
            return;
        }

        try {
            $this->attestation->verify($record, $type->credentialRequirements(), $type->authenticatorRequirements());
        } catch (FidoMetadataUnavailableException $e) {
            throw new ServiceUnavailableHttpException(60, 'Hardware security key verification is temporarily unavailable. Try again later or use another second factor.', $e);
        } catch (AttestationRejectedException $e) {
            if ($e instanceof CompromisedAuthenticatorException) {
                $this->disableCompromisedCredential($credential, $e);
            }

            throw $this->untrustedCredentialException($credential->user, $e);
        }
    }

    private function disableCompromisedCredential(WebAuthnCredential $credential, CompromisedAuthenticatorException $reason): void
    {
        $this->em->wrapInTransaction(function () use ($credential, $reason): void {
            // Keep disabled keys enrolled so losing the last usable key cannot turn off MFA
            $credential->disable();
            $credential->user->invalidateAllSessions();
            $this->em->persist(AuditRecord::webAuthnCredentialDisabled($credential, $reason->getMessage()));
        });

        $this->notifyChange($credential, 'disabled');
    }

    private function untrustedCredentialException(User $user, ?AttestationRejectedException $previous = null): BadCredentialsException
    {
        $message = $this->secondFactors->canUseBackupCodes($user) ? 'webauthn.error.disabled_credential' : 'webauthn.error.disabled_credential_no_backup';

        return new BadCredentialsException($message, previous: $previous);
    }

    private function persistChange(WebAuthnCredential $credential, AuditLogEventType $type, ?string $previousName = null): void
    {
        $this->em->persist(AuditRecord::webAuthnCredentialChanged($credential, $type, previousName: $previousName));
        $this->em->flush();
    }

    /** @param 'added'|'removed'|'disabled' $action */
    private function notifyChange(WebAuthnCredential $credential, string $action): void
    {
        $this->notifier->notifyChange(
            $credential->user->getEmail(),
            template: 'email/webauthn_changed.txt.twig',
            subject: 'Passkey or security key '.$action.' on Packagist.org',
            username: $credential->user->getUsername(),
            action: $action,
        );
    }

    private function registrationOptions(User $user, CredentialType $credentialType): PublicKeyCredentialCreationOptions
    {
        return $this->creationOptions->create(
            $credentialType->creationProfile(),
            new PublicKeyCredentialUserEntity($user->getUsername(), $user->getWebAuthnUserHandle(), $user->getUsername()),
            $this->descriptors($user->getWebAuthnCredentials()),
        );
    }

    private function registrationCredential(User $user, string $response): WebAuthnCredential
    {
        $credentialType = CredentialType::Regular;

        try {
            $key = $this->decodeCredential($response);
            // Use the server-stored enrollment choice, never a flag supplied with the response
            $challenge = $key->response->clientDataJSON->challenge;
            $credentialType = $this->optionsStorage->getCredentialType($challenge);
            $options = $this->optionsStorage->get($challenge)->getPublicKeyCredentialOptions();

            if (!$options instanceof PublicKeyCredentialCreationOptions || !hash_equals($user->getWebAuthnUserHandle(), $options->user->id)) {
                throw new \UnexpectedValueException('Registration options do not match the account.');
            }

            $record = $this->validateRegistration($key, $options);

            $credential = new WebAuthnCredential($user, $record);

            if ($credentialType->requiresAttestation()) {
                $description = $this->attestation->verify(
                    $record,
                    $credentialType->credentialRequirements(),
                    $credentialType->authenticatorRequirements(),
                );
                $credential->recordAttestation($credentialType, $description);
            }

            return $credential;
        } catch (CertificateRevocationListException|ExpiredWebAuthnChallengeException|FidoMetadataUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BadCredentialsException($credentialType === CredentialType::Regular
                ? 'webauthn.error.invalid_registration' : 'webauthn.error.invalid_attestation', previous: $e);
        }
    }

    private function validateRegistration(PublicKeyCredential $key, PublicKeyCredentialCreationOptions $options): CredentialRecord
    {
        if (!$key->response instanceof AuthenticatorAttestationResponse) {
            throw new \UnexpectedValueException('Expected an attestation response.');
        }

        $record = $this->registrationValidator->check($key->response, $options, $this->rpId);

        if (!hash_equals($record->publicKeyCredentialId, $key->rawId)) {
            throw new \UnexpectedValueException('Credential IDs do not match.');
        }

        return $record;
    }

    private function validateAssertion(WebAuthnCredential $credential, PublicKeyCredential $assertion, PublicKeyCredentialRequestOptions $options): CredentialRecord
    {
        if (!$assertion->response instanceof AuthenticatorAssertionResponse) {
            throw new \UnexpectedValueException('Expected an assertion response.');
        }

        // Keep validator mutations off the managed entity until the assertion succeeds
        return $this->assertionValidator->check($credential->toCredentialRecord(), $assertion->response, $options, $this->rpId, $credential->user->getWebAuthnUserHandle());
    }

    private function decodeCredential(string $response): PublicKeyCredential
    {
        if (\strlen($response) > 65536) {
            throw new BadCredentialsException('Credential response is too large.');
        }

        return $this->serializer->deserialize($response, PublicKeyCredential::class, 'json');
    }

    /**
     * @param list<WebAuthnCredential> $credentials
     *
     * @return list<PublicKeyCredentialDescriptor>
     */
    private function descriptors(array $credentials): array
    {
        return array_map(
            static fn (WebAuthnCredential $credential): PublicKeyCredentialDescriptor => $credential->getPublicKeyCredentialDescriptor(),
            $credentials,
        );
    }
}
