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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Nothing accepts uploads, and PHP's multipart parser can read a different form than the raw body
 * holds, which would let signed bodies say one thing and the parsed form another.
 */
class MultipartRejectionListener
{
    #[AsEventListener(priority: 256)]
    public function onRequest(RequestEvent $event): void
    {
        if (str_starts_with(strtolower(ltrim((string) $event->getRequest()->headers->get('Content-Type'))), 'multipart/')) {
            $event->setResponse(new Response('Multipart request bodies are not supported, send the form urlencoded or the payload as JSON.', Response::HTTP_UNSUPPORTED_MEDIA_TYPE, ['Content-Type' => 'text/plain']));
        }
    }
}
