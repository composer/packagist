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

use App\Entity\User;
use Predis\Client;
use Predis\PredisException;

/**
 * Lets the profile page send one confirmation link per user every WAIT_MINUTES.
 * Without this limit a user could send many mails to an address that is not theirs.
 */
class EmailConfirmationRateLimiter
{
    public const int WAIT_MINUTES = 5;

    public function __construct(
        private readonly Client $redisCache,
    ) {
    }

    /**
     * Returns true if a link can be sent now, and starts the wait time.
     */
    public function acquire(User $user): bool
    {
        try {
            return (string) $this->redisCache->set('email-confirmation:user:'.$user->getId(), '1', 'EX', self::WAIT_MINUTES * 60, 'NX') === 'OK';
        } catch (PredisException) {
            // In case of an Redis outage still allow sending
            return true;
        }
    }
}
