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

namespace App\Entity;

use App\Security\WebAuthn\CredentialType;
use App\User\DateDisplay;
use App\Validator\NotReservedWord;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Scheb\TwoFactorBundle\Model\TrustedDeviceInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Why an admin froze a user account. Mirrors {@see PackageFreezeReason}.
 *
 * A null freeze reason on the User means the account is not frozen. New cases can be added over
 * time; some (e.g. Temporary) are expected to be surfaced in an admin review queue later.
 */
enum UserFreezeReason: string
{
    case Spam = 'spam';
    case BadActor = 'bad_actor'; // malware / malicious actor
    case Temporary = 'temporary'; // benign/temporary hold, pending review

    public function translationKey(): string
    {
        return 'user_freeze_reasons.'.$this->value;
    }
}

#[ORM\Entity(repositoryClass: 'App\Entity\UserRepository')]
#[ORM\Table(name: 'fos_user')]
#[ORM\UniqueConstraint(name: 'user_webauthn_handle_idx', columns: ['webAuthnUserHandle'])]
#[ORM\Index(name: 'user_frozen_idx', columns: ['frozen', 'frozenAt'])]
#[ORM\Index(name: 'user_github_id_idx', columns: ['githubId'])]
#[UniqueEntity(fields: ['usernameCanonical'], message: 'There is already an account with this username', errorPath: 'username')]
#[UniqueEntity(fields: ['emailCanonical'], message: 'There is already an account with this email', errorPath: 'email')]
class User implements UserInterface, TwoFactorInterface, BackupCodeInterface, TrustedDeviceInterface, EquatableInterface, PasswordAuthenticatedUserInterface, LegacyPasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 191)]
    #[Assert\Length(min: 2, max: 191, groups: ['Profile', 'Registration'])]
    #[Assert\Regex(pattern: '{^[^/"\r\n><#\[\]]{2,100}$}')]
    #[Assert\NotBlank(groups: ['Profile', 'Registration'])]
    #[NotReservedWord(groups: ['Profile', 'Registration'])]
    private string $username;

    #[ORM\Column(type: 'string', name: 'username_canonical', length: 191, unique: true)]
    private string $usernameCanonical;

    #[ORM\Column(type: 'string', length: 191)]
    #[Assert\Length(min: 2, max: 191, groups: ['Profile', 'Registration'])]
    #[Assert\Email(groups: ['Profile', 'Registration'])]
    #[Assert\NotBlank(groups: ['Profile', 'Registration'])]
    private string $email;

    #[ORM\Column(type: 'string', name: 'email_canonical', length: 191, unique: true)]
    private string $emailCanonical;

    #[ORM\Column(type: 'boolean')]
    private bool $enabled = false;

    /**
     * The time when the user confirmed the current address in $email, or null if it is not confirmed.
     * A change of the address sets it back to null.
     *
     * `enabled` is different: it only records that the address used at registration was confirmed.
     *
     * The allowed email domains policy of an organization checks $emailVerifiedAt, not `enabled`, so the
     * policy accepts only an address that is proven to belong to the user.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    /**
     * Admin-controlled account freeze, independent of the email-confirmation `enabled` flag.
     * If set, the value is the reason the account was frozen; null means not frozen. A frozen
     * account cannot log in, reset its password, authenticate via API token, or be used as a
     * maintainer; only an admin can unfreeze it.
     */
    #[ORM\Column(nullable: true)]
    private ?UserFreezeReason $frozen = null;

    /**
     * When the account was frozen (null when not frozen). Denormalized purely so the admin review
     * queue can order/paginate cheaply; the UserFrozen audit log stays canonical for who/why.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $frozenAt = null;

    /**
     * @var array<string>
     */
    #[ORM\Column(type: 'json')]
    private array $roles = [];

    /**
     * @var string The hashed password
     */
    #[ORM\Column(type: 'string')]
    private string $password;

    /**
     * The salt to use for hashing.
     */
    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $salt = null;

    #[ORM\Column(type: 'datetime_immutable', name: 'last_login', nullable: true)]
    private ?\DateTimeImmutable $lastLogin = null;

    /**
     * Random string sent to the user email address in order to verify it.
     */
    #[ORM\Column(type: 'string', name: 'confirmation_token', length: 180, nullable: true, unique: true)]
    private ?string $confirmationToken = null;

    #[ORM\Column(type: 'datetime_immutable', name: 'password_requested_at', nullable: true)]
    private ?\DateTimeImmutable $passwordRequestedAt = null;

    /**
     * @var Collection<int, Package>&Selectable<int, Package>
     */
    #[ORM\ManyToMany(targetEntity: Package::class, mappedBy: 'maintainers')]
    private Collection $packages;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', length: 40)]
    private string $apiToken;

    #[ORM\Column(type: 'string', length: 40)]
    private string $safeApiToken;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $githubId = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $githubToken = null;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $githubScope = null;

    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    private bool $failureNotifications = true;

    /**
     * @var non-empty-string|null
     */
    #[ORM\Column(name: 'totpSecret', type: 'string', nullable: true)]
    private ?string $totpSecret = null;

    #[ORM\Column(type: 'string', length: 8, nullable: true)]
    private ?string $backupCode = null;

    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 0])]
    private int $sessionBuster = 0;

    /** @var Collection<int, WebAuthnCredential> */
    #[ORM\OneToMany(mappedBy: 'user', targetEntity: WebAuthnCredential::class, cascade: ['persist'])]
    private Collection $webAuthnCredentials;

    #[ORM\Column(length: 64)]
    private string $webAuthnUserHandle;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $advancedAccountProtectionEnabledAt = null;

    /**
     * User preferences that need no column of their own.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $attributes = null;

    public DateDisplay $dateDisplay {
        get => DateDisplay::tryFrom($this->attributes['dateDisplay'] ?? '') ?? DateDisplay::RelativeUtc;
        set {
            $this->attributes['dateDisplay'] = $value->value;
        }
    }

    public function __construct()
    {
        $this->packages = new ArrayCollection();
        $this->webAuthnCredentials = new ArrayCollection();
        $this->webAuthnUserHandle = bin2hex(random_bytes(32));
        $this->createdAt = new \DateTimeImmutable();
        $this->initializeApiToken();
        $this->initializeSafeApiToken();
    }

    public function __toString(): string
    {
        return (string) $this->getUsername();
    }

    /**
     * @return array{name: string, avatar_url: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->getUsername(),
            'avatar_url' => $this->getGravatarUrl(),
        ];
    }

    public function addPackage(Package $packages): void
    {
        $this->packages[] = $packages;
    }

    /**
     * @return Collection<int, Package>&Selectable<int, Package>
     */
    public function getPackages(): Collection
    {
        return $this->packages;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setApiToken(string $apiToken): void
    {
        $this->apiToken = $apiToken;
    }

    public function getApiToken(): string
    {
        return $this->apiToken;
    }

    public function setSafeApiToken(string $apiToken): void
    {
        $this->safeApiToken = $apiToken;
    }

    public function getSafeApiToken(): string
    {
        return $this->safeApiToken;
    }

    public function getGithubId(): ?string
    {
        return $this->githubId;
    }

    public function getGithubUsername(): ?string
    {
        if ($this->githubId) {
            if (!$this->githubToken) {
                return null;
            }

            $ctxt = ['http' => ['header' => ['User-Agent: packagist.org', 'Authorization: token '.$this->githubToken]]];
            $res = @file_get_contents('https://api.github.com/user', false, stream_context_create($ctxt));
            if (!$res || !($res = json_decode($res, true))) {
                return null;
            }

            return $res['login'];
        }

        return null;
    }

    public function setGithubId(?string $githubId): void
    {
        $this->githubId = $githubId;
    }

    public function getGithubToken(): ?string
    {
        return $this->githubToken;
    }

    public function setGithubToken(?string $githubToken): void
    {
        $this->githubToken = $githubToken;
    }

    public function getGithubScope(): ?string
    {
        return $this->githubScope;
    }

    public function setGithubScope(?string $githubScope): void
    {
        $this->githubScope = $githubScope;
    }

    public function setFailureNotifications(bool $failureNotifications): void
    {
        $this->failureNotifications = $failureNotifications;
    }

    public function getFailureNotifications(): bool
    {
        return $this->failureNotifications;
    }

    public function isNotifiableForFailures(): bool
    {
        return $this->failureNotifications;
    }

    public function getGravatarUrl(): string
    {
        return 'https://www.gravatar.com/avatar/'.hash('sha256', strtolower($this->getEmail())).'?d=identicon';
    }

    /**
     * @param non-empty-string|null $secret
     */
    public function setTotpSecret(?string $secret): void
    {
        $this->totpSecret = $secret;
        $this->invalidateAllSessions();
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpSecret ? true : false;
    }

    public function hasSecondFactorAuthenticationEnabled(): bool
    {
        return $this->isTotpAuthenticationEnabled() || $this->getWebAuthnCredentials() !== [];
    }

    /** @return list<WebAuthnCredential> */
    public function getWebAuthnCredentials(): array
    {
        return array_values($this->webAuthnCredentials->filter(static fn (WebAuthnCredential $credential): bool => $credential->revokedAt === null)->toArray());
    }

    public function hasVerifiedHardwareKey(): bool
    {
        // Disabled keys still protect the account until explicitly removed or reset by support
        return array_any($this->getWebAuthnCredentials(), static fn (WebAuthnCredential $key): bool => $key->credentialType === CredentialType::VerifiedHardware);
    }

    public function hasAdvancedAccountProtection(): bool
    {
        return $this->advancedAccountProtectionEnabledAt !== null;
    }

    public function getAdvancedAccountProtectionEnabledAt(): ?\DateTimeImmutable
    {
        return $this->advancedAccountProtectionEnabledAt;
    }

    public function enableAdvancedAccountProtection(\DateTimeImmutable $now): void
    {
        $this->advancedAccountProtectionEnabledAt = $now;
    }

    public function disableAdvancedAccountProtection(): void
    {
        $this->advancedAccountProtectionEnabledAt = null;
    }

    public function findWebAuthnCredential(string $id): ?WebAuthnCredential
    {
        foreach ($this->getWebAuthnCredentials() as $credential) {
            if ($credential->id === $id) {
                return $credential;
            }
        }

        return null;
    }

    public function addWebAuthnCredential(WebAuthnCredential $credential): void
    {
        if ($credential->user !== $this) {
            throw new \InvalidArgumentException('The credential belongs to another account.');
        }
        $this->webAuthnCredentials->add($credential);
        $this->invalidateAllSessions();
    }

    public function getWebAuthnUserHandle(): string
    {
        return $this->webAuthnUserHandle;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return $this->username;
    }

    public function getTotpAuthenticationConfiguration(): TotpConfigurationInterface
    {
        \Webmozart\Assert\Assert::notNull($this->totpSecret);

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function isBackupCode(string $code): bool
    {
        return $this->backupCode !== null && hash_equals($this->backupCode, $code);
    }

    public function invalidateBackupCode(string $code): void
    {
        $this->backupCode = null;
    }

    public function invalidateAllBackupCodes(): void
    {
        $this->backupCode = null;
    }

    public function setBackupCode(string $code): void
    {
        $this->backupCode = $code;
    }

    public function addRole(string $role): void
    {
        $role = strtoupper($role);
        if ($role === 'ROLE_USER') {
            return;
        }

        if (!\in_array($role, $this->roles, true)) {
            $this->roles[] = $role;
        }
    }

    /**
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        return [
            $this->password,
            $this->salt,
            $this->usernameCanonical,
            $this->username,
            $this->enabled,
            $this->id,
            $this->email,
            $this->emailCanonical,
            'session_buster' => $this->sessionBuster,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        [
            $this->password,
            $this->salt,
            $this->usernameCanonical,
            $this->username,
            $this->enabled,
            $this->id,
            $this->email,
            $this->emailCanonical,
        ] = $data;

        // session_buster might not be available yet in the session
        $this->sessionBuster = $data['session_buster'] ?? 0;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getUserIdentifier(): string
    {
        if ($this->usernameCanonical === '') {
            throw new \LogicException('usernameCanonical cannot be empty string');
        }

        return $this->usernameCanonical;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getUsernameCanonical(): string
    {
        return $this->usernameCanonical;
    }

    public function getSalt(): ?string
    {
        return $this->salt;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getEmailCanonical(): string
    {
        return $this->emailCanonical;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function getLastLogin(): ?\DateTimeImmutable
    {
        return $this->lastLogin;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;

        // we need to make sure to have at least one role
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    public function hasRole(string $role): bool
    {
        return \in_array(strtoupper($role), $this->getRoles(), true);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function isFrozen(): bool
    {
        return null !== $this->frozen;
    }

    public function getFreezeReason(): ?UserFreezeReason
    {
        return $this->frozen;
    }

    /**
     * An account is active (allowed to authenticate and be used) when its email is confirmed and
     * it is not frozen by an admin.
     */
    public function isAccountActive(): bool
    {
        return $this->enabled && !$this->isFrozen();
    }

    public function removeRole(string $role): void
    {
        if (false !== $key = array_search(strtoupper($role), $this->roles, true)) {
            unset($this->roles[$key]);
            $this->roles = array_values($this->roles);
        }
    }

    public function setUsername(string $username): void
    {
        $this->username = $username;
        $this->setUsernameCanonical($username);
    }

    public function setUsernameCanonical(string $usernameCanonical): void
    {
        $this->usernameCanonical = mb_strtolower($usernameCanonical);
    }

    public function setSalt(?string $salt): void
    {
        $this->salt = $salt;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
        $this->setEmailCanonical($email);
    }

    public function markEmailVerified(\DateTimeImmutable $verifiedAt): void
    {
        $this->emailVerifiedAt = $verifiedAt;
    }

    public function isEmailVerified(): bool
    {
        return $this->emailVerifiedAt !== null;
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function setEmailCanonical(string $emailCanonical): void
    {
        $emailCanonical = mb_strtolower($emailCanonical);
        if (!isset($this->emailCanonical) || $this->emailCanonical !== $emailCanonical) {
            $this->emailVerifiedAt = null;
        }

        $this->emailCanonical = $emailCanonical;
    }

    public function setEnabled(bool $boolean): void
    {
        $this->enabled = $boolean;
    }

    public function freeze(UserFreezeReason $reason): void
    {
        $this->frozen = $reason;
        $this->frozenAt = new \DateTimeImmutable();
    }

    public function unfreeze(): void
    {
        $this->frozen = null;
        $this->frozenAt = null;
    }

    public function getFrozenAt(): ?\DateTimeImmutable
    {
        return $this->frozenAt;
    }

    public function setPassword(string $password): void
    {
        $this->password = $password;
    }

    public function setLastLogin(?\DateTimeImmutable $time = null): void
    {
        $this->lastLogin = $time;
    }

    public function setPasswordRequestedAt(?\DateTimeImmutable $date = null): void
    {
        $this->passwordRequestedAt = $date;
    }

    public function resetPasswordRequest(): void
    {
        $this->setPasswordRequestedAt(null);
        $this->clearConfirmationToken();
    }

    /**
     * Gets the timestamp that the user requested a password reset.
     */
    public function getPasswordRequestedAt(): ?\DateTimeImmutable
    {
        return $this->passwordRequestedAt;
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): void
    {
        $this->roles = [];

        foreach ($roles as $role) {
            $this->addRole($role);
        }
    }

    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        if ($this->getEmailCanonical() !== $user->getEmailCanonical()) {
            return false;
        }

        if ($this->getUsername() !== $user->getUsername()) {
            return false;
        }

        if ($this->getPassword() !== $user->getPassword()) {
            return false;
        }

        if ($this->getSessionBuster() !== $user->getSessionBuster()) {
            return false;
        }

        return (!$this->getPassword() && !$user->getPassword()) || ($this->getPassword() && $user->getPassword() && hash_equals($this->getPassword(), $user->getPassword()));
    }

    public function initializeApiToken(): void
    {
        $this->apiToken = bin2hex(random_bytes(20));
    }

    public function initializeSafeApiToken(): void
    {
        $this->safeApiToken = bin2hex(random_bytes(20));
    }

    public function getConfirmationToken(): ?string
    {
        return $this->confirmationToken;
    }

    public function initializeConfirmationToken(): void
    {
        $this->confirmationToken = bin2hex(random_bytes(20));
    }

    public function clearConfirmationToken(): void
    {
        $this->confirmationToken = null;
    }

    public function isPasswordRequestExpired(int $ttl): bool
    {
        return !$this->getPasswordRequestedAt() instanceof \DateTimeImmutable || $this->getPasswordRequestedAt()->getTimestamp() + $ttl <= time();
    }

    public function getSessionBuster(): int
    {
        return $this->sessionBuster;
    }

    public function invalidateAllSessions(): void
    {
        $this->sessionBuster = ($this->sessionBuster + 1) % 65535;
    }

    public function getTrustedTokenVersion(): int
    {
        return $this->sessionBuster;
    }
}
