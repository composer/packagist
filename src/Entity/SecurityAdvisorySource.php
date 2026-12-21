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

use App\SecurityAdvisory\GitHubRepositorySecurityAdvisoriesSource;
use App\SecurityAdvisory\RemoteSecurityAdvisory;
use App\SecurityAdvisory\Severity;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'security_advisory_source')]
#[ORM\Index(name: 'source_source_idx', columns: ['source'])]
class SecurityAdvisorySource
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: SecurityAdvisory::class, inversedBy: 'sources')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private SecurityAdvisory $securityAdvisory;

    #[ORM\Id]
    #[ORM\Column(type: 'string')]
    private string $remoteId;

    #[ORM\Id]
    #[ORM\Column(type: 'string')]
    private string $source;

    #[ORM\Column(nullable: true)]
    private ?Severity $severity;

    /**
     * Global identifiers (CVE, GHSA, ...) this source reports for the advisory, used to link
     * advisories across sources
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $aliases;

    /**
     * @param list<string> $aliases
     */
    public function __construct(SecurityAdvisory $securityAdvisory, string $remoteId, string $source, ?Severity $severity, array $aliases = [])
    {
        $this->securityAdvisory = $securityAdvisory;
        $this->remoteId = $remoteId;
        $this->source = $source;
        $this->severity = $severity;
        $this->aliases = $aliases;
    }

    public function getRemoteId(): string
    {
        return $this->remoteId;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getDisplayName(): string
    {
        return self::getDisplayNameOf($this->source);
    }

    public static function getDisplayNameOf(string $source): string
    {
        return match ($source) {
            GitHubRepositorySecurityAdvisoriesSource::SOURCE_NAME => 'Maintainer (via GitHub)',
            default => $source,
        };
    }

    public function getSeverity(): ?Severity
    {
        return $this->severity;
    }

    /**
     * @return list<string>
     */
    public function getAliases(): array
    {
        return $this->aliases ?? [];
    }

    /**
     * @return bool whether anything changed
     */
    public function update(RemoteSecurityAdvisory $advisory): bool
    {
        $oldAliases = $this->getAliases();
        $newAliases = $advisory->aliases;
        sort($oldAliases);
        sort($newAliases);
        // alias order follows the upstream API order, which can change without the advisory changing
        if ($this->remoteId === $advisory->id && $this->severity === $advisory->severity && $oldAliases === $newAliases) {
            return false;
        }

        $this->remoteId = $advisory->id;
        $this->severity = $advisory->severity;
        $this->aliases = $advisory->aliases;

        return true;
    }
}
