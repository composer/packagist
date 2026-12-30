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

namespace App\Log\Display;

use App\Entity\PackageTransparencyLog;
use App\Log\TransparencyLogEventType;

/**
 * Builds display objects for the public transparency log from already-scrubbed entries.
 *
 * Separate from {@see AuditLogDisplayFactory} because it reads scrubbed attributes (no IP, no
 * emails, no internal notes), so it needs no Security service to hide anything.
 */
class TransparencyLogDisplayFactory extends AbstractLogDisplayFactory
{
    /**
     * @param iterable<PackageTransparencyLog> $entries
     * @param array<string, int>               $packageCounts packages per account event, by source id, for the "and N more packages" link
     *
     * @return list<LogDisplayInterface>
     */
    public function build(iterable $entries, array $packageCounts = []): array
    {
        $displays = [];
        foreach ($entries as $entry) {
            $displays[] = $this->buildSingle($entry, $packageCounts[(string) $entry->sourceAuditLogId] ?? 1);
        }

        return $displays;
    }

    public function buildSingle(PackageTransparencyLog $entry, int $packageCount = 1): LogDisplayInterface
    {
        $attributes = $entry->attributes;

        return match ($entry->type) {
            TransparencyLogEventType::MaintainerAdded, TransparencyLogEventType::MaintainerRemoved => new Event\MaintainerChangeDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $this->buildActor($attributes['user'] ?? null),
                $this->buildActor($attributes['actor'] ?? null),
                invitedBy: isset($attributes['invited_by']) ? $this->buildActor($attributes['invited_by']) : null,
            ),
            TransparencyLogEventType::PackageTransferred => new Event\PackageTransferredDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['previous_maintainers'] ?? [],
                $attributes['current_maintainers'] ?? [],
                $this->buildActor($attributes['actor'] ?? null),
                invitedBy: isset($attributes['invited_by']) ? $this->buildActor($attributes['invited_by']) : null,
            ),
            TransparencyLogEventType::PackageCreated, TransparencyLogEventType::RemoteIdsRecorded, TransparencyLogEventType::PackageUnabandoned, TransparencyLogEventType::PackageUnfrozen => new Event\PackageWithRepositoryDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository'] ?? null,
                // only on moderator submissions
                isset($attributes['user']) ? $this->buildActor($attributes['user']) : null,
                $this->buildActor($attributes['actor'] ?? null),
                remoteId: $attributes['remote_id'] ?? null,
                remoteOwnerId: $attributes['remote_owner_id'] ?? null,
            ),
            TransparencyLogEventType::CanonicalUrlChanged => new Event\CanonicalUrlChangedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository_from'] ?? null,
                $attributes['repository_to'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
                remoteOwnerIdFrom: $attributes['remote_owner_id_from'] ?? null,
                remoteOwnerIdTo: $attributes['remote_owner_id_to'] ?? null,
            ),
            TransparencyLogEventType::RemoteIdChanged => new Event\RemoteIdChangedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository'] ?? null,
                $attributes['remote_id_from'] ?? null,
                $attributes['remote_id_to'] ?? null,
                $attributes['reason'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
                remoteOwnerIdFrom: $attributes['remote_owner_id_from'] ?? null,
                remoteOwnerIdTo: $attributes['remote_owner_id_to'] ?? null,
            ),
            TransparencyLogEventType::PackageAbandoned => new Event\PackageAbandonedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository'] ?? null,
                $attributes['replacement_package'] ?? null,
                $attributes['reason'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::PackageFrozen => new Event\PackageFrozenDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository'] ?? null,
                $attributes['reason'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::PackageDeleted => new Event\PackageDeletedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['repository'] ?? null,
                $attributes['reason'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::VersionCreated => new Event\VersionCreatedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['version'],
                $attributes['metadata']['source']['reference'] ?? null,
                $attributes['metadata']['dist']['reference'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
                distShasum: $attributes['metadata']['dist']['shasum'] ?? null,
                versionNormalized: $attributes['metadata']['version_normalized'] ?? null,
                sourceType: $attributes['metadata']['source']['type'] ?? null,
                sourceUrl: $attributes['metadata']['source']['url'] ?? null,
                distType: $attributes['metadata']['dist']['type'] ?? null,
                distUrl: $attributes['metadata']['dist']['url'] ?? null,
            ),
            TransparencyLogEventType::VersionDeleted => new Event\VersionDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['version'],
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::VersionSoftDeleted => new Event\VersionSoftDeletedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['version'],
                $attributes['reason'],
                $attributes['reasonText'] ?? null,
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::VersionRecovered => new Event\VersionRecoveredDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['version'],
                $attributes['previousReason'],
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::VersionReferenceChangeBlocked => new Event\VersionReferenceChangeBlockedDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['name'],
                $attributes['version'],
                $attributes['ref_from'] ?? null,
                $attributes['ref_to'],
                $this->buildActor($attributes['actor'] ?? null),
            ),
            TransparencyLogEventType::WebAuthnCredentialAdded, TransparencyLogEventType::WebAuthnCredentialDeleted,
            TransparencyLogEventType::WebAuthnCredentialDisabled,
            TransparencyLogEventType::TotpAuthenticationActivated, TransparencyLogEventType::TotpAuthenticationDeactivated,
            TransparencyLogEventType::AdvancedAccountProtectionEnabled, TransparencyLogEventType::AdvancedAccountProtectionDisabled,
            TransparencyLogEventType::PasswordReset, TransparencyLogEventType::PasswordChanged,
            TransparencyLogEventType::EmailChanged, TransparencyLogEventType::GitHubLinkedWithUser, TransparencyLogEventType::GitHubDisconnectedFromUser => new Event\MaintainerAccountEventDisplay(
                $entry->type,
                $entry->datetime,
                $attributes['user']['username'],
                $attributes['user']['id'] ?? null,
                $entry->packageName,
                $this->buildActor($attributes['actor'] ?? null),
                $attributes['github_username'] ?? null,
                $attributes['github_id'] ?? null,
                (string) $entry->sourceAuditLogId,
                $packageCount - 1,
            ),
        };
    }
}
