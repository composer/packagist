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

namespace App\Package;

final readonly class RemoteIdMismatch
{
    public function __construct(
        public RemoteIdMismatchVerdict $verdict,
        /** Where the known repository lives now, for {@see RemoteIdMismatchVerdict::OtherOwner} */
        public ?string $knownRepositoryName = null,
        /** Adopted, but popular enough that admins should double-check it */
        public bool $notifyAdmins = false,
    ) {
    }

    public function describe(string $knownRemoteId, string $newRemoteId): string
    {
        return match ($this->verdict) {
            RemoteIdMismatchVerdict::Matches => 'Repository id '.$newRemoteId.' matches again',
            RemoteIdMismatchVerdict::SameOwner => 'Repository '.$knownRemoteId.' was replaced by '.$newRemoteId.' from the same owner',
            RemoteIdMismatchVerdict::GracePeriod => 'Repository '.$knownRemoteId.' was deleted, adopted '.$newRemoteId.' during the grace period',
            RemoteIdMismatchVerdict::LowDownloads => 'Repository '.$knownRemoteId.' was deleted, adopted '.$newRemoteId.' as the package has few downloads',
            RemoteIdMismatchVerdict::OtherOwner => 'Repository '.$knownRemoteId.' now lives at '.$this->knownRepositoryName.', the package URL points to '.$newRemoteId.' from another owner',
            RemoteIdMismatchVerdict::OwnerChanged => '' === $knownRemoteId
                ? 'The repository was deleted, the package URL now points to '.$newRemoteId
                : 'Repository '.$knownRemoteId.' was replaced by '.$newRemoteId.' from another account',
            RemoteIdMismatchVerdict::Popular => 'Repository '.$knownRemoteId.' was deleted, the package URL points to '.$newRemoteId,
            RemoteIdMismatchVerdict::Unsupported => 'Repository id '.$knownRemoteId.' does not match '.$newRemoteId,
            RemoteIdMismatchVerdict::Unknown => 'Could not check whether '.$knownRemoteId.' may be replaced by '.$newRemoteId,
        };
    }
}
