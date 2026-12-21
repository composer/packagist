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

namespace App\Tests\Log;

use App\Audit\AbandonmentReason;
use App\Audit\VersionDeletionReason;
use App\Entity\AuditRecord;
use App\Entity\MaintainerInvitation;
use App\Entity\Package;
use App\Entity\PackageFreezeReason;
use App\Entity\User;
use App\Entity\Version;
use App\Entity\WebAuthnCredential;
use App\Log\AuditLogEventType;
use App\Log\TransparencyLogEventType;
use App\Log\TransparencyLogScrubber;
use App\Package\RemoteIdMismatchVerdict;
use App\Security\WebAuthn\CredentialType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

class TransparencyLogScrubberTest extends TestCase
{
    /**
     * Every value fed into a fixture that must never reach the transparency log includes this marker string
     */
    private const string PRIVATE_MARKER = 'must-not-be-published';

    /**
     * Keys that must never survive scrubbing at any depth.
     */
    private const array PRIVATE_KEYS_AT_ANY_DEPTH = ['email', 'email_from', 'email_to', 'internalReason', 'internalReasonText', 'internal_note'];

    /**
     * The only keys a scrubbed version_created `metadata` blob may contain, as dotted paths: the
     * artifact identity {@see TransparencyLogScrubber} publishes. Anything else in the blob is
     * free-form publisher content and must not reach the log.
     */
    private const array PUBLISHABLE_METADATA_PATHS = [
        'version_normalized',
        'source.type', 'source.url', 'source.reference',
        'dist.type', 'dist.url', 'dist.reference', 'dist.shasum',
    ];

    /**
     * Top-level attributes deliberately kept out of the public log, per record type. Types absent
     * here publish every attribute they carry.
     *
     * `version_created`'s metadata is reduced rather than withheld, so the key survives and the
     * pinned public set above is what covers its contents.
     *
     * @var array<string, list<string>>
     */
    private const array WITHHELD_ATTRIBUTES = [
        'package_frozen' => ['internalReason'],
        'package_deleted' => ['internalReason'],
        'version_soft_deleted' => ['internalReasonText'],
        'email_changed' => ['email_from', 'email_to'],
        'totp_deactivated' => ['reason'],
        'webauthn_credential_added' => ['authenticatorDescription', 'credentialId', 'credentialName', 'credentialType'],
        'webauthn_credential_deleted' => ['authenticatorDescription', 'credentialId', 'credentialName', 'credentialType'],
        'webauthn_credential_disabled' => ['authenticatorDescription', 'credentialId', 'credentialName', 'credentialType', 'reason'],
    ];

    private const string PACKAGE_NAME = 'acme/widget';
    private const string REPOSITORY = 'https://github.com/acme/widget';
    private const string VERSION = '1.2.3';
    private const string SOURCE_REFERENCE = 'aaaaaaabbbbbbbcccccccdddddddeeeeeeefffffff';

    private const array MAINTAINER = ['id' => 11, 'username' => 'maintainer'];
    private const array ADMIN = ['id' => 22, 'username' => 'admin'];
    private const array NEW_OWNER = ['id' => 33, 'username' => 'newowner'];

    public function testAttributesNotOnTheAllowListAreDropped(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::PackageDeleted, [
            'name' => self::PACKAGE_NAME,
            'repository' => self::REPOSITORY,
            'reason' => 'public takedown notice',
            'internalReason' => 'reporter jane@example.com, ticket #42',
            'some_new_attribute' => self::PRIVATE_MARKER,
            'actor' => ['id' => 7, 'username' => 'bob', 'email' => 'bob@example.com'],
        ]);

        self::assertSame([
            'name' => self::PACKAGE_NAME,
            'repository' => self::REPOSITORY,
            'reason' => 'public takedown notice',
            'actor' => ['id' => 7, 'username' => 'bob'],
        ], $scrubbed);
    }

    /**
     * Not rejected: an extra key is a new attribute, not a shape change.
     */
    public function testExtraKeysInsideAUserAreDropped(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::PackageTransferred, [
            'name' => self::PACKAGE_NAME,
            'actor' => ['username' => 'admin', 'profile' => ['email' => self::PRIVATE_MARKER]],
            'previous_maintainers' => [['id' => 1, 'username' => 'old', 'email' => self::PRIVATE_MARKER]],
            'current_maintainers' => [],
        ]);

        self::assertSame([
            'name' => self::PACKAGE_NAME,
            'actor' => ['username' => 'admin'],
            'previous_maintainers' => [['id' => 1, 'username' => 'old']],
            'current_maintainers' => [],
        ], $scrubbed);
    }

    /**
     * For ref_from, null means there was no previous reference.
     */
    public function testNullIsPublishedAsNull(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionReferenceChangeBlocked, [
            'name' => self::PACKAGE_NAME,
            'version' => self::VERSION,
            'ref_from' => null,
            'ref_to' => 'bbbbbbb',
        ]);

        self::assertSame(['name' => self::PACKAGE_NAME, 'version' => self::VERSION, 'ref_from' => null, 'ref_to' => 'bbbbbbb'], $scrubbed);
    }

    /**
     * @return iterable<string, array{AuditLogEventType, string, mixed}>
     */
    public static function wronglyShapedAttributes(): iterable
    {
        yield 'nested scalar' => [AuditLogEventType::GitHubLinkedWithUser, 'github_username', ['login' => 'octo', 'token' => self::PRIVATE_MARKER]];
        yield 'user without username' => [AuditLogEventType::PasswordChanged, 'actor', ['id' => 7, 'email' => self::PRIVATE_MARKER]];
        yield 'user with a non-int id' => [AuditLogEventType::PasswordChanged, 'user', ['id' => self::PRIVATE_MARKER, 'username' => 'bob']];
        yield 'user that is an int' => [AuditLogEventType::PasswordChanged, 'actor', 42];
        yield 'user list that is a string' => [AuditLogEventType::PackageTransferred, 'current_maintainers', self::PRIVATE_MARKER];
        yield 'user list that is a map' => [AuditLogEventType::PackageTransferred, 'current_maintainers', ['owner' => ['id' => 1, 'username' => 'bob']]];
        yield 'user list with one invalid item' => [AuditLogEventType::PackageTransferred, 'previous_maintainers', [['id' => 1, 'username' => 'old'], ['id' => 2, 'email' => self::PRIVATE_MARKER]]];
    }

    /**
     * Dropping the value instead would go unnoticed.
     */
    #[DataProvider('wronglyShapedAttributes')]
    public function testWronglyShapedPublishedAttributeIsRejected(AuditLogEventType $type, string $key, mixed $value): void
    {
        try {
            new TransparencyLogScrubber()->scrub($type, [$key => $value]);
            self::fail('a wrongly shaped '.$key.' must be rejected');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('"'.$key.'"', $e->getMessage());
            self::assertStringContainsString($type->value, $e->getMessage());
            // the message is logged
            self::assertStringNotContainsString(self::PRIVATE_MARKER, $e->getMessage());
        }
    }

    /**
     * Publisher content: nothing publishable in it is normal.
     */
    public function testMetadataThatIsNotABlobIsDroppedRatherThanRejected(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionCreated, [
            'name' => self::PACKAGE_NAME,
            'metadata' => 'not a blob',
        ]);

        self::assertSame(['name' => self::PACKAGE_NAME], $scrubbed);
    }

    public function testRecordTypesOutOfScopePublishNothing(): void
    {
        self::assertNull(TransparencyLogEventType::fromAuditLogEventType(AuditLogEventType::UserCreated));

        self::assertSame([], new TransparencyLogScrubber()->scrub(AuditLogEventType::UserCreated, ['user' => self::MAINTAINER, 'actor' => 'self']));
    }

    /**
     * The blob is reduced to the artifact identity: keeping the reference is what makes a
     * version_created leaf verifiable, keeping the rest would put unbounded publisher content into
     * bytes that can never be redacted.
     */
    public function testVersionMetadataIsReducedToTheArtifactIdentity(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionCreated, [
            'name' => self::PACKAGE_NAME,
            'version' => self::VERSION,
            'metadata' => self::versionMetadata(),
        ]);

        self::assertSame([
            'version_normalized' => '1.2.3.0',
            'source' => ['type' => 'git', 'url' => self::REPOSITORY.'.git', 'reference' => self::SOURCE_REFERENCE],
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/acme/widget/zipball/'.self::SOURCE_REFERENCE, 'reference' => self::SOURCE_REFERENCE],
        ], $scrubbed['metadata']);
    }

    /**
     * Nested structures cannot be smuggled through a published section, and a missing or empty value
     * is left out rather than published as null, so the leaf bytes stay trivially canonical.
     */
    public function testOnlyNonEmptyStringsSurviveTheMetadataReduction(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionCreated, [
            'metadata' => [
                'version_normalized' => '',
                'source' => ['type' => 'git', 'url' => null, 'reference' => ['nested' => self::PRIVATE_MARKER]],
                'dist' => ['reference' => 'abc123', 'shasum' => 'def456'],
            ],
        ]);

        self::assertSame([
            'source' => ['type' => 'git'],
            'dist' => ['reference' => 'abc123', 'shasum' => 'def456'],
        ], $scrubbed['metadata']);
    }

    public function testMetadataIsDroppedWhenNothingPublishableIsLeft(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionCreated, [
            'name' => self::PACKAGE_NAME,
            'metadata' => ['description' => 'no references at all', 'source' => [], 'dist' => null],
        ]);

        self::assertArrayNotHasKey('metadata', $scrubbed);
        self::assertSame(self::PACKAGE_NAME, $scrubbed['name']);
    }

    /**
     * Only version_created carries a blob today. Should another record type grow one, it is dropped
     * until someone decides what of it is publishable, rather than published by omission.
     */
    public function testMetadataOnAnyOtherRecordTypeIsDropped(): void
    {
        $scrubbed = new TransparencyLogScrubber()->scrub(AuditLogEventType::VersionDeleted, [
            'name' => self::PACKAGE_NAME,
            'metadata' => ['source' => ['reference' => 'abc123']],
        ]);

        self::assertArrayNotHasKey('metadata', $scrubbed);
    }

    /**
     * Scrubs a real audit record of every type we project and pins the exact result.
     *
     * @param array<string, mixed> $expectedScrubbedAttributes
     */
    #[DataProvider('projectedRecords')]
    public function testProjectedRecordIsScrubbedToExactlyThePublicAttributes(AuditLogEventType $type, AuditRecord $record, array $expectedScrubbedAttributes): void
    {
        self::assertSame($type, $record->type, 'the fixture must build the record type it claims to cover');
        self::assertNotNull(TransparencyLogEventType::fromAuditLogEventType($type), $type->value.' is not projected, so it does not belong in this data set');

        $scrubbed = new TransparencyLogScrubber()->scrub($type, $record->attributes);

        self::assertSame(
            self::flatten($expectedScrubbedAttributes),
            self::flatten($scrubbed),
            $type->value.': scrubbed attributes differ from the pinned public set. If an attribute was added to the audit record, decide whether it is publishable before updating this expectation.',
        );

        self::assertSame([], self::privateValuePaths($scrubbed), $type->value.': private data survived scrubbing');
        self::assertSame([], self::privateKeyPaths($scrubbed), $type->value.': a private key survived scrubbing');

        // The other direction: an attribute the record carries but the log does not publish is only
        // acceptable if it was pinned as withheld, so a new attribute cannot be quietly left out
        // either.
        $withheld = array_values(array_diff(array_keys($record->attributes), array_keys($scrubbed)));
        sort($withheld);
        self::assertSame(
            self::WITHHELD_ATTRIBUTES[$type->value] ?? [],
            $withheld,
            $type->value.': an attribute is kept out of the public log without being pinned as withheld (or a pinned one is now published).',
        );
    }

    /**
     * Ensure that every projected audit record type is tested
     */
    public function testEveryProjectedAuditLogEventTypeHasAFixture(): void
    {
        $covered = [];
        foreach (self::projectedRecords() as [$type]) {
            $covered[] = $type->value;
        }

        self::assertSame(array_unique($covered), $covered, 'each projected audit record type should be covered exactly once');

        $projected = array_map(static fn (AuditLogEventType $type): string => $type->value, TransparencyLogEventType::projectedAuditLogEventTypes());

        sort($covered);
        sort($projected);
        self::assertSame($projected, $covered, 'every projected audit record type needs a scrubbing fixture in '.self::class.'::projectedRecords()');
    }

    /**
     * A fixture that stops feeding private data would keep passing while testing nothing, so the set
     * of record types whose fixtures carry private data is pinned too.
     */
    public function testFixturesStillFeedPrivateDataIntoEveryRecordThatCanCarryIt(): void
    {
        $carryingPrivateData = [];
        foreach (self::projectedRecords() as [$type, $record]) {
            if (self::privateValuePaths($record->attributes) !== []) {
                $carryingPrivateData[] = $type->value;
            }
        }

        sort($carryingPrivateData);
        self::assertSame([
            // email_from/email_to
            'email_changed',
            // admin-only internalReason
            'package_deleted',
            // admin-only internalReason
            'package_frozen',
            // the reason can name a support request
            'totp_deactivated',
            // the version metadata blob, which carries author emails among other things
            'version_created',
            // admin-only internalReasonText
            'version_soft_deleted',
            // authenticator model names stay private
            'webauthn_credential_added',
            'webauthn_credential_deleted',
            'webauthn_credential_disabled',
        ], $carryingPrivateData, 'a fixture no longer feeds private data into the scrubber, so its removal is no longer covered');
    }

    /**
     * One fixture per projected audit record type, keyed by the type value.
     *
     * @return iterable<string, array{AuditLogEventType, AuditRecord, array<string, mixed>}>
     */
    public static function projectedRecords(): iterable
    {
        $package = self::package();
        $version = self::version($package);
        $maintainer = self::user(self::MAINTAINER);
        $admin = self::user(self::ADMIN);
        $newOwner = self::user(self::NEW_OWNER);

        // package ownership
        yield 'maintainer_added' => [
            AuditLogEventType::MaintainerAdded,
            // covers the optional inviting user
            AuditRecord::maintainerAdded($package, $maintainer, $maintainer, new MaintainerInvitation($package, $maintainer, $admin)),
            ['name' => self::PACKAGE_NAME, 'user' => self::MAINTAINER, 'actor' => self::MAINTAINER, 'invited_by' => self::ADMIN],
        ];

        yield 'maintainer_removed' => [
            AuditLogEventType::MaintainerRemoved,
            AuditRecord::maintainerRemoved($package, $maintainer, $admin),
            ['name' => self::PACKAGE_NAME, 'user' => self::MAINTAINER, 'actor' => self::ADMIN],
        ];

        yield 'package_transferred' => [
            AuditLogEventType::PackageTransferred,
            // covers the optional inviting user
            AuditRecord::packageTransferred($package, $newOwner, [$maintainer], [$newOwner], new MaintainerInvitation($package, $newOwner, $admin)),
            [
                'name' => self::PACKAGE_NAME,
                'actor' => self::NEW_OWNER,
                'previous_maintainers' => [self::MAINTAINER],
                'current_maintainers' => [self::NEW_OWNER],
                'invited_by' => self::ADMIN,
            ],
        ];

        // package management
        $createdPackage = self::package();
        $createdPackage->setRemoteId('github.com/1', '10');
        yield 'package_created' => [
            AuditLogEventType::PackageCreated,
            // covers the optional maintainer
            AuditRecord::packageCreated($createdPackage, $admin, $maintainer),
            ['name' => self::PACKAGE_NAME, 'repository' => self::REPOSITORY, 'remote_id' => 'github.com/1', 'remote_owner_id' => '10', 'actor' => self::ADMIN, 'user' => self::MAINTAINER],
        ];

        // a transfer to another account
        $transferredPackage = self::package();
        $transferredPackage->setRemoteId('github.com/1', '11');
        yield 'canonical_url_changed' => [
            AuditLogEventType::CanonicalUrlChanged,
            AuditRecord::canonicalUrlChange($transferredPackage, $maintainer, 'https://github.com/acme/old-widget', '10'),
            [
                'name' => self::PACKAGE_NAME,
                'repository_from' => 'https://github.com/acme/old-widget',
                'repository_to' => self::REPOSITORY,
                'remote_owner_id_from' => '10',
                'remote_owner_id_to' => '11',
                'actor' => self::MAINTAINER,
            ],
        ];

        yield 'remote_ids_recorded' => [
            AuditLogEventType::RemoteIdsRecorded,
            AuditRecord::remoteIdsRecorded($transferredPackage),
            [
                'name' => self::PACKAGE_NAME,
                'repository' => self::REPOSITORY,
                'remote_id' => 'github.com/1',
                'remote_owner_id' => '11',
                'actor' => 'automation',
            ],
        ];

        $movedPackage = self::package();
        $movedPackage->setRemoteId('github.com/2', '20');
        yield 'remote_id_changed' => [
            AuditLogEventType::RemoteIdChanged,
            AuditRecord::remoteIdChanged($movedPackage, 'github.com/1', '20', RemoteIdMismatchVerdict::SameOwner),
            [
                'name' => self::PACKAGE_NAME,
                'repository' => self::REPOSITORY,
                'remote_id_from' => 'github.com/1',
                'remote_id_to' => 'github.com/2',
                'remote_owner_id_from' => '20',
                'remote_owner_id_to' => '20',
                'reason' => 'same_owner',
                'actor' => 'automation',
            ],
        ];

        yield 'package_abandoned' => [
            AuditLogEventType::PackageAbandoned,
            AuditRecord::packageAbandoned($package, $maintainer, 'acme/replacement', AbandonmentReason::Manual),
            [
                'name' => self::PACKAGE_NAME,
                'repository' => self::REPOSITORY,
                'replacement_package' => 'acme/replacement',
                'reason' => 'manual',
                'actor' => self::MAINTAINER,
            ],
        ];

        yield 'package_unabandoned' => [
            AuditLogEventType::PackageUnabandoned,
            AuditRecord::packageUnabandoned($package, $maintainer),
            ['name' => self::PACKAGE_NAME, 'repository' => self::REPOSITORY, 'actor' => self::MAINTAINER],
        ];

        yield 'package_frozen' => [
            AuditLogEventType::PackageFrozen,
            AuditRecord::packageFrozen($package, $admin, PackageFreezeReason::Malware, internalReason: 'reported by jane, ticket '.self::PRIVATE_MARKER),
            [
                'name' => self::PACKAGE_NAME,
                'repository' => self::REPOSITORY,
                'reason' => 'malware',
                'actor' => self::ADMIN,
            ],
        ];

        yield 'package_unfrozen' => [
            AuditLogEventType::PackageUnfrozen,
            AuditRecord::packageUnfrozen($package, $admin),
            ['name' => self::PACKAGE_NAME, 'repository' => self::REPOSITORY, 'actor' => self::ADMIN],
        ];

        yield 'package_deleted' => [
            AuditLogEventType::PackageDeleted,
            AuditRecord::packageDeleted($package, $admin, 'violates the terms of service', 'reported by jane, ticket '.self::PRIVATE_MARKER),
            [
                'name' => self::PACKAGE_NAME,
                'repository' => self::REPOSITORY,
                'reason' => 'violates the terms of service',
                'actor' => self::ADMIN,
            ],
        ];

        // version
        yield 'version_created' => [
            AuditLogEventType::VersionCreated,
            AuditRecord::versionCreated($version, self::versionMetadata(), null),
            [
                'name' => self::PACKAGE_NAME,
                'version' => self::VERSION,
                'actor' => 'automation',
                // the artifact identity survives, the rest of the publisher's composer.json does not
                'metadata' => [
                    'version_normalized' => '1.2.3.0',
                    'source' => ['type' => 'git', 'url' => self::REPOSITORY.'.git', 'reference' => self::SOURCE_REFERENCE],
                    'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/acme/widget/zipball/'.self::SOURCE_REFERENCE, 'reference' => self::SOURCE_REFERENCE],
                ],
            ],
        ];

        yield 'version_reference_change_blocked' => [
            AuditLogEventType::VersionReferenceChangeBlocked,
            AuditRecord::versionReferenceChangeBlocked($package, self::VERSION, 'aaaaaaa', 'bbbbbbb'),
            ['name' => self::PACKAGE_NAME, 'version' => self::VERSION, 'ref_from' => 'aaaaaaa', 'ref_to' => 'bbbbbbb'],
        ];

        yield 'version_deleted' => [
            AuditLogEventType::VersionDeleted,
            AuditRecord::versionDeleted($version, $maintainer),
            ['name' => self::PACKAGE_NAME, 'version' => self::VERSION, 'actor' => self::MAINTAINER],
        ];

        yield 'version_soft_deleted' => [
            AuditLogEventType::VersionSoftDeleted,
            AuditRecord::versionSoftDeleted($version, VersionDeletionReason::DeletedByAdmin, 'contains a leaked credential', 'reported by jane, ticket '.self::PRIVATE_MARKER, $admin),
            [
                'name' => self::PACKAGE_NAME,
                'version' => self::VERSION,
                'reason' => 'admin',
                'reasonText' => 'contains a leaked credential',
                'actor' => self::ADMIN,
            ],
        ];

        yield 'version_recovered' => [
            AuditLogEventType::VersionRecovered,
            AuditRecord::versionRecovered($version, VersionDeletionReason::Hidden, $admin),
            ['name' => self::PACKAGE_NAME, 'version' => self::VERSION, 'previousReason' => 'hidden', 'actor' => self::ADMIN],
        ];

        // account security
        $credential = new WebAuthnCredential($maintainer, CredentialRecord::create(
            'credential-id', 'public-key', [], 'none', EmptyTrustPath::create(), Uuid::v4(), 'public-key', 'user-handle', 0,
        ));

        $credential->recordAttestation(CredentialType::VerifiedHardware, self::PRIVATE_MARKER);

        yield 'webauthn_credential_added' => [
            AuditLogEventType::WebAuthnCredentialAdded,
            AuditRecord::webAuthnCredentialChanged($credential, AuditLogEventType::WebAuthnCredentialAdded, $admin),
            ['user' => self::MAINTAINER, 'actor' => self::ADMIN],
        ];

        yield 'webauthn_credential_deleted' => [
            AuditLogEventType::WebAuthnCredentialDeleted,
            AuditRecord::webAuthnCredentialChanged($credential, AuditLogEventType::WebAuthnCredentialDeleted, $admin),
            ['user' => self::MAINTAINER, 'actor' => self::ADMIN],
        ];

        yield 'webauthn_credential_disabled' => [
            AuditLogEventType::WebAuthnCredentialDisabled,
            AuditRecord::webAuthnCredentialDisabled($credential, self::PRIVATE_MARKER),
            ['user' => self::MAINTAINER, 'actor' => 'automation'],
        ];

        yield 'totp_activated' => [
            AuditLogEventType::TotpAuthenticationActivated,
            AuditRecord::totpAuthenticationActivated($maintainer, $maintainer),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'totp_deactivated' => [
            AuditLogEventType::TotpAuthenticationDeactivated,
            AuditRecord::totpAuthenticationDeactivated($maintainer, $admin, 'Reset by support, request '.self::PRIVATE_MARKER),
            ['user' => self::MAINTAINER, 'actor' => self::ADMIN],
        ];

        yield 'advanced_account_protection_enabled' => [
            AuditLogEventType::AdvancedAccountProtectionEnabled,
            AuditRecord::advancedAccountProtectionEnabled($maintainer),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'advanced_account_protection_disabled' => [
            AuditLogEventType::AdvancedAccountProtectionDisabled,
            AuditRecord::advancedAccountProtectionDisabled($maintainer),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'password_reset' => [
            AuditLogEventType::PasswordReset,
            AuditRecord::passwordReset($maintainer, $maintainer),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'password_changed' => [
            AuditLogEventType::PasswordChanged,
            AuditRecord::passwordChanged($maintainer, $maintainer),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'email_changed' => [
            AuditLogEventType::EmailChanged,
            AuditRecord::emailChanged(
                self::user(self::MAINTAINER, 'new.'.self::PRIVATE_MARKER.'@example.org'),
                $maintainer,
                'old.'.self::PRIVATE_MARKER.'@example.org',
            ),
            ['user' => self::MAINTAINER, 'actor' => self::MAINTAINER],
        ];

        yield 'github_linked_with_user' => [
            AuditLogEventType::GitHubLinkedWithUser,
            AuditRecord::gitHubLinkedWithUser($maintainer, $maintainer, 'octo-maintainer', 4242),
            [
                'user' => self::MAINTAINER,
                'github_username' => 'octo-maintainer',
                'github_id' => 4242,
                'actor' => self::MAINTAINER,
            ],
        ];

        yield 'github_disconnected_from_user' => [
            AuditLogEventType::GitHubDisconnectedFromUser,
            AuditRecord::gitHubDisconnectedFromUser($maintainer, $admin),
            ['user' => self::MAINTAINER, 'actor' => self::ADMIN],
        ];
    }

    /**
     * A trimmed-down version metadata blob. Only the source/dist identity is published; the author
     * emails and the free-form fields around them are the reason the blob must never be copied
     * verbatim into an immutable log.
     *
     * @return array<string, mixed>
     */
    private static function versionMetadata(): array
    {
        return [
            'name' => self::PACKAGE_NAME,
            'version' => self::VERSION,
            'version_normalized' => '1.2.3.0',
            'description' => 'a widget',
            'authors' => [['name' => 'Jane Doe', 'email' => 'jane.'.self::PRIVATE_MARKER.'@example.org']],
            'source' => ['type' => 'git', 'url' => self::REPOSITORY.'.git', 'reference' => self::SOURCE_REFERENCE],
            // GitHub reports no checksum for a zipball, so an empty shasum is the common case
            'dist' => ['type' => 'zip', 'url' => 'https://api.github.com/repos/acme/widget/zipball/'.self::SOURCE_REFERENCE, 'reference' => self::SOURCE_REFERENCE, 'shasum' => ''],
            'support' => ['email' => 'support.'.self::PRIVATE_MARKER.'@example.org', 'issues' => 'https://github.com/acme/widget/issues'],
            'require' => ['php' => '^8.4'],
            'extra' => ['branch-alias' => ['dev-main' => '1.x-dev'], 'private-note' => self::PRIVATE_MARKER],
        ];
    }

    private static function package(): Package
    {
        $package = new Package();
        $package->setName(self::PACKAGE_NAME);
        // set directly to avoid the network-based initialization setRepository() triggers
        new \ReflectionProperty($package, 'repository')->setValue($package, self::REPOSITORY);
        new \ReflectionProperty($package, 'id')->setValue($package, 42);

        return $package;
    }

    private static function version(Package $package): Version
    {
        $version = new Version();
        $version->setPackage($package);
        $version->setName($package->getName());
        $version->setVersion(self::VERSION);

        return $version;
    }

    /**
     * @param array{id: int, username: string} $data
     */
    private static function user(array $data, string $email = 'maintainer@example.org'): User
    {
        $user = new User();
        $user->setUsername($data['username']);
        $user->setEmail($email);
        new \ReflectionProperty($user, 'id')->setValue($user, $data['id']);

        return $user;
    }

    /**
     * Paths whose key or value carries the private marker.
     *
     * @param array<array-key, mixed> $attributes
     *
     * @return list<string>
     */
    private static function privateValuePaths(array $attributes): array
    {
        $found = [];
        foreach (self::flatten($attributes) as $path => $value) {
            if (str_contains($path, self::PRIVATE_MARKER) || (\is_string($value) && str_contains($value, self::PRIVATE_MARKER))) {
                $found[] = $path;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * Paths held under a key that must have been scrubbed, regardless of the value it carries: a
     * denylisted key at any depth, or anything inside the metadata blob that is not published.
     *
     * @param array<string, mixed> $attributes
     *
     * @return list<string>
     */
    private static function privateKeyPaths(array $attributes): array
    {
        $found = [];
        foreach (array_keys(self::flatten($attributes['metadata'] ?? [])) as $path) {
            if (!\in_array($path, self::PUBLISHABLE_METADATA_PATHS, true)) {
                $found[] = 'metadata.'.$path;
            }
        }

        foreach (array_keys(self::flatten($attributes)) as $path) {
            foreach (self::PRIVATE_KEYS_AT_ANY_DEPTH as $key) {
                if ($path === $key || str_ends_with($path, '.'.$key)) {
                    $found[] = $path;
                }
            }
        }

        sort($found);

        return array_values(array_unique($found));
    }

    /**
     * Flattens an attribute tree into dotted path => leaf value pairs, so expectations compare exact
     * keys and value types without depending on attribute ordering.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function flatten(array $value, string $prefix = ''): array
    {
        $flat = [];
        foreach ($value as $key => $item) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (\is_array($item) && $item !== []) {
                $flat = [...$flat, ...self::flatten($item, $path)];
                continue;
            }

            $flat[$path] = $item;
        }

        ksort($flat);

        return $flat;
    }
}
