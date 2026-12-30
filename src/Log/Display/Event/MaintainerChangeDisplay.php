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
 * A maintainer being added to or removed from a package; which one it is, is the type label.
 */
readonly class MaintainerChangeDisplay extends AbstractLogDisplay
{
    public function __construct(
        private LogEventType $type,
        \DateTimeImmutable $datetime,
        public string $packageName,
        public ActorDisplay $maintainer,
        ActorDisplay $actor,
        ?string $ip = null,
        /** Who sent the invitation. Null for removals and for maintainers added without an invitation. */
        public ?ActorDisplay $invitedBy = null,
    ) {
        parent::__construct($datetime, $actor, $ip);
    }

    public function getType(): LogEventType
    {
        return $this->type;
    }

    public function getTemplateName(): string
    {
        return 'log/display/maintainer_change.html.twig';
    }
}
