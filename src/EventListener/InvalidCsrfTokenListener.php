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

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Exception\InvalidCsrfTokenException;

/**
 * Hands a failed #[IsCsrfTokenValid] check to the firewall as an access denial, so a session that
 * was restored from the remember-me cookie (which clears the CSRF tokens) is sent to the login page
 * instead of a bare 403.
 */
class InvalidCsrfTokenListener
{
    // Ahead of the firewall's exception listener (priority 1), which only handles AccessDeniedException
    #[AsEventListener(priority: 32)]
    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ($exception instanceof InvalidCsrfTokenException) {
            $event->setThrowable(new AccessDeniedException($exception->getMessage(), $exception));
        }
    }
}
