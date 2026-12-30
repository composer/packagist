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
 * Lets a user change their email address on the profile page at most MAX_PER_HOUR times per hour.
 * Each change sends a notice to the old and the new address, so without this limit a user could
 * send many mails to addresses that are not theirs. Fails open on Redis outages.
 */
class EmailChangeRateLimiter
{
    public const int MAX_PER_HOUR = 5;

    public function __construct(
        private readonly Client $redisCache,
    ) {
    }

    /**
     * Returns true if the change is allowed, and counts it.
     */
    public function acquire(User $user): bool
    {
        $key = 'email-change:user:'.$user->getId();

        try {
            $count = $this->redisCache->incr($key);
            if ($count === 1) {
                $this->redisCache->expire($key, 3600);
            }
        } catch (PredisException) {
            return true;
        }

        return $count <= self::MAX_PER_HOUR;
    }
}
