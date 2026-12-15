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

namespace App\Log\Display\Event;

use App\Log\Display\AbstractLogDisplay;
use App\Log\Display\ActorDisplay;
use App\Log\LogEventType;

/**
 * Package events whose only details are the repository and its ids: created / repository ids recorded / unabandoned / unfrozen.
 */
readonly class PackageWithRepositoryDisplay extends AbstractLogDisplay
{
    public function __construct(
        private LogEventType $type,
        \DateTimeImmutable $datetime,
        public string $packageName,
        public ?string $repository,
        // null unless the package ended up with someone other than the actor
        public ?ActorDisplay $maintainer,
        ActorDisplay $actor,
        ?string $ip = null,
        public ?string $remoteId = null,
        public ?string $remoteOwnerId = null,
    ) {
        parent::__construct($datetime, $actor, $ip);
    }

    public function getType(): LogEventType
    {
        return $this->type;
    }

    public function getTemplateName(): string
    {
        return 'log/display/package_with_repository.html.twig';
    }
}
