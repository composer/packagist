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

namespace App\Security;

use App\Entity\AuditRecord;
use App\Entity\User;
use App\Util\DoctrineTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;

/**
 * Handling of the email changes. Class is currently used by the profile page and the
 * admin form on the public profile.
 */
class EmailChangeHandler
{
    use DoctrineTrait;

    public function __construct(
        private readonly UserNotifier $userNotifier,
        private readonly EmailVerifier $emailVerifier,
        private readonly EmailConfirmationRateLimiter $rateLimiter,
        private readonly ManagerRegistry $doctrine,
        private readonly string $mailFromEmail,
        private readonly string $mailFromName,
    ) {
    }

    /**
     * $user must already have the new address. $reason is the text of the mail that tells the old
     * and the new address about the change.
     *
     * Returns true if a confirmation link was sent to the new address.
     */
    public function handleChange(User $user, string $oldEmail, User $actor, string $reason, bool $rateLimited): bool
    {
        $user->resetPasswordRequest();
        $this->getEM()->persist(AuditRecord::emailChanged($user, $actor, $oldEmail));
        $this->getEM()->persist($user);
        $this->getEM()->flush();

        $this->userNotifier->notifyChange($oldEmail, $reason);
        $this->userNotifier->notifyChange($user->getEmail(), $reason);

        // A new address is saved as not confirmed (see User::setEmailCanonical()). A change of the
        // letter case only keeps the address confirmed.
        if ($user->isEmailVerified()) {
            return false;
        }

        return $this->sendConfirmationLink($user, $rateLimited);
    }

    /**
     * With $rateLimited, returns false and sends nothing if the user got a link less than
     * EmailConfirmationRateLimiter::WAIT_MINUTES ago.
     */
    public function sendConfirmationLink(User $user, bool $rateLimited): bool
    {
        if ($rateLimited && !$this->rateLimiter->acquire($user)) {
            return false;
        }

        $this->emailVerifier->sendEmailConfirmation(
            // The profile route needs a login, which an account that was never enabled cannot do
            $user->isEnabled() ? 'profile_confirm_email' : 'register_confirm_email',
            $user,
            new TemplatedEmail()
                ->from(new Address($this->mailFromEmail, $this->mailFromName))
                ->to($user->getEmail())
                ->subject('Please confirm your email')
                ->htmlTemplate('registration/confirmation_email.html.twig')
                ->textTemplate('registration/confirmation_email.txt.twig'),
        );

        return true;
    }
}
