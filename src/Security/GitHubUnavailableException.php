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

use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

class GitHubUnavailableException extends CustomUserMessageAuthenticationException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('GitHub did not respond as expected, please try logging in again in a moment.', [], 0, $previous);
    }
}
