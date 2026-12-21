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

readonly class PackageTransferredDisplay extends AbstractLogDisplay
{
    public function __construct(
        private LogEventType $type,
        \DateTimeImmutable $datetime,
        public string $packageName,
        /** @var list<array{id: int|null, username: string}> $previousMaintainers */
        public array $previousMaintainers,
        /** @var list<array{id: int|null, username: string}> $currentMaintainers */
        public array $currentMaintainers,
        ActorDisplay $actor,
        ?string $ip = null,
        /** Who sent the invitation. Null if the transfer did not wait for an accepted invitation. */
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
        return 'log/display/package_transferred.html.twig';
    }
}
