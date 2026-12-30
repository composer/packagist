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

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * What remains of a security advisory once it is withdrawn at its sources or merged into another
 * one, so its id keeps resolving. Kept out of security_advisory, which the sync matches against
 * and whose unique keys the replacement advisory may take over.
 */
#[ORM\Entity]
#[ORM\Table(name: 'security_advisory_withdrawal')]
#[ORM\Index(name: 'cve_idx', columns: ['cve'])]
class SecurityAdvisoryWithdrawal
{
    #[ORM\Column]
    public readonly \DateTimeImmutable $withdrawnAt;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        public readonly string $packagistAdvisoryId,
        #[ORM\Column]
        public readonly string $packageName,
        #[ORM\Column]
        public readonly string $title,
        #[ORM\Column(nullable: true)]
        public readonly ?string $cve,
        #[ORM\Column(nullable: true)]
        public readonly ?string $mergedInto,
    ) {
        $this->withdrawnAt = new \DateTimeImmutable();
    }

    public static function fromAdvisory(SecurityAdvisory $advisory): self
    {
        return new self(
            $advisory->getPackagistAdvisoryId(),
            $advisory->getPackageName(),
            $advisory->getTitle(),
            $advisory->getCve(),
            $advisory->mergedInto?->getPackagistAdvisoryId(),
        );
    }
}
