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

namespace App\Tests\EventListener;

use App\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

class MultipartRejectionListenerTest extends IntegrationTestCase
{
    #[TestWith(['multipart/form-data; boundary=x'])]
    #[TestWith([' Multipart/Mixed; boundary=x'])]
    public function testMultipartBodiesAreRejected(string $contentType): void
    {
        $this->client->request('POST', '/api/github', ['payload' => '{}'], [], ['CONTENT_TYPE' => $contentType], "--x\r\nContent-Disposition: form-data; name=\"payload\"\r\n\r\n{}\r\n--x--\r\n");
        $this->assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $this->client->getResponse()->getStatusCode());
    }

    public function testUrlencodedFormsAreAccepted(): void
    {
        $this->client->request('POST', '/api/github', ['payload' => '{}'], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'payload=%7B%7D');
        $this->assertNotSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $this->client->getResponse()->getStatusCode());
    }
}
