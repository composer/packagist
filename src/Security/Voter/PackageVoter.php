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

use App\Entity\Package;
use App\Entity\User;
use App\Model\DownloadManager;
use App\Security\Api\ApiToken;
use App\Security\Api\ApiType;
use Predis\PredisException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<value-of<PackageActions>, Package|null>
 */
class PackageVoter extends Voter
{
    public function __construct(
        private Security $security,
        private DownloadManager $downloadManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        $action = PackageActions::tryFrom($attribute);

        // creating has no package to vote on yet
        return $subject instanceof Package ? $action instanceof PackageActions : PackageActions::Create === $action && null === $subject;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        // the user must be logged in
        if (!$user instanceof User) {
            return false;
        }

        $action = PackageActions::from($attribute);

        if ($token instanceof ApiToken && !$token->allows(self::requiredApiType($action))) {
            return false;
        }

        if (PackageActions::Create === $action) {
            return true;
        }

        /** @var Package $package */
        $package = $subject;

        return match ($action) {
            PackageActions::Abandon => $this->canEdit($package, $user),
            PackageActions::Delete => $this->canDelete($package, $user),
            PackageActions::ViewHiddenVersion, PackageActions::DeleteVersion, PackageActions::RecoverVersion => $this->canDeleteVersion($package, $user),
            PackageActions::AdminDeleteVersion,
            PackageActions::HideVersion => $this->canAdministerVersion(),
            PackageActions::AdminSubmit => $this->canSubmitForOtherUsers(),
            PackageActions::Edit => $this->canEdit($package, $user),
            PackageActions::AddMaintainer, PackageActions::RemoveMaintainer, PackageActions::TransferPackage => $this->canManageMaintainers($package, $user),
            PackageActions::Update => $package->isMaintainer($user) || $this->security->isGranted('ROLE_UPDATE_PACKAGES'),
        };
    }

    /**
     * The safe API token is leak-tolerant, so it only allows reads and non-destructive actions.
     */
    private static function requiredApiType(PackageActions $action): ApiType
    {
        return match ($action) {
            PackageActions::Update, PackageActions::ViewHiddenVersion => ApiType::Safe,
            default => ApiType::Unsafe,
        };
    }

    /**
     * Privileged version-management actions reserved for administrators: deleting with a public
     * reason and hiding from non-maintainers. The role check is the current implementation detail;
     * call sites should depend on this voter, not on the role directly.
     */
    private function canAdministerVersion(): bool
    {
        return $this->security->isGranted('ROLE_DELETE_PACKAGES');
    }

    /**
     * Submitting a package for someone else, which also waives the vendor ownership check, is a
     * moderation action. Deliberately has no maintainer branch: the subject is a not-yet-persisted
     * Package, so any maintainer-based check would be trivially satisfiable.
     */
    private function canSubmitForOtherUsers(): bool
    {
        return $this->security->isGranted('ROLE_EDIT_PACKAGES');
    }

    private function canDelete(Package $package, User $user): bool
    {
        if ($this->security->isGranted('ROLE_DELETE_PACKAGES')) {
            return true;
        }

        // non maintainers can not delete
        if (!$package->isMaintainer($user)) {
            return false;
        }

        // deleting it would drop the freeze and free up the name for resubmission
        if ($package->getFreezeReason()?->suppressesPackage()) {
            return false;
        }

        try {
            $downloads = $this->downloadManager->getDownloads($package);
        } catch (PredisException $e) {
            return false;
        }

        // more than 1000 downloads = established package, do not allow deletion by maintainers
        // unless it has 0 monthly downloads then it is maybe just unused at this point
        if ($downloads['total'] > 1_000 && $downloads['monthly'] > 0) {
            return false;
        }

        return true;
    }

    private function canDeleteVersion(Package $package, User $user): bool
    {
        if ($this->security->isGranted('ROLE_DELETE_PACKAGES')) {
            return true;
        }

        // only maintainers can delete
        return $package->isMaintainer($user);
    }

    private function canEdit(Package $package, User $user): bool
    {
        if ($this->security->isGranted('ROLE_EDIT_PACKAGES')) {
            return true;
        }

        // non maintainers can not edit
        if (!$package->isMaintainer($user)) {
            return false;
        }

        return true;
    }

    private function canManageMaintainers(Package $package, User $user): bool
    {
        if ($this->security->isGranted('ROLE_EDIT_PACKAGES')) {
            return true;
        }

        if (!$package->isMaintainer($user)) {
            return false;
        }

        return !$package->getFreezeReason()?->suppressesPackage();
    }

    public function supportsAttribute(string $attribute): bool
    {
        return PackageActions::tryFrom($attribute) instanceof PackageActions;
    }

    public function supportsType(string $subjectType): bool
    {
        return 'null' === $subjectType || is_a($subjectType, Package::class, true);
    }
}
