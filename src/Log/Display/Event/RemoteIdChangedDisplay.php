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
use App\Package\RemoteIdMismatchVerdict;

readonly class RemoteIdChangedDisplay extends AbstractLogDisplay
{
    public function __construct(
        private LogEventType $type,
        \DateTimeImmutable $datetime,
        public string $packageName,
        public ?string $repository,
        public ?string $remoteIdFrom,
        public ?string $remoteIdTo,
        public ?string $reason,
        ActorDisplay $actor,
        ?string $ip = null,
        public ?string $remoteOwnerIdFrom = null,
        public ?string $remoteOwnerIdTo = null,
    ) {
        parent::__construct($datetime, $actor, $ip);
    }

    public function getReasonTranslationKey(): ?string
    {
        return $this->reasonTranslationKey($this->reason, RemoteIdMismatchVerdict::class, 'remote_id_change_reason');
    }

    public function getType(): LogEventType
    {
        return $this->type;
    }

    public function getTemplateName(): string
    {
        return 'log/display/remote_id_changed.html.twig';
    }
}
