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
use Symfony\Component\HttpFoundation\Exception\SignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;

class EmailVerifier
{
    use DoctrineTrait;

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private UriSigner $uriSigner,
        private MailerInterface $mailer,
        private ManagerRegistry $doctrine,
    ) {
    }

    public function sendEmailConfirmation(string $verifyEmailRouteName, UserInterface $user, TemplatedEmail $email): void
    {
        if (!$user instanceof User) {
            throw new \UnexpectedValueException('Expected '.User::class.', got '.$user::class);
        }

        $url = $this->urlGenerator->generate($verifyEmailRouteName, ['id' => $user->getId()], UrlGeneratorInterface::ABSOLUTE_URL);

        $context = $email->getContext();
        // the email is the signature's version, so changing it invalidates links sent to the old address
        $context['signedUrl'] = $this->uriSigner->sign($url, new \DateInterval('PT1H'), $user->getEmail());

        $email->context($context);

        $this->mailer->send($email);
    }

    /**
     * @return bool false if the account was enabled and its email confirmed already, in which case nothing changes
     *
     * @throws SignedUriException
     */
    public function handleEmailConfirmation(Request $request, UserInterface $user): bool
    {
        if (!$user instanceof User) {
            throw new \UnexpectedValueException('Expected '.User::class.', got '.$user::class);
        }

        $emailToVerify = $user->getEmail();
        $this->uriSigner->verify($request, $emailToVerify);

        // An enabled account can still have an address that is not confirmed, for example after an
        // address change on the profile page. A link sent to that address must confirm it.
        if ($user->isEnabled() && $user->isEmailVerified()) {
            return false;
        }

        $user->setEnabled(true);
        $user->markEmailVerified(new \DateTimeImmutable());

        $this->getEM()->persist(AuditRecord::userVerified($user, $user, $emailToVerify));
        $this->getEM()->persist($user);
        $this->getEM()->flush();

        return true;
    }
}
