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

namespace App\QueryFilter\User;

use App\QueryFilter\QueryFilterInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class RolesFilter implements QueryFilterInterface
{
    private const string KEY = 'roles';
    public const string NON_DEFAULT = 'non_default';
    public const string ADMIN = 'admin';

    private function __construct(private readonly string $value)
    {
    }

    /**
     * @param InputBag<string> $bag
     */
    public static function fromQuery(InputBag $bag): self
    {
        $value = trim($bag->getString(self::KEY));

        if ($value !== '' && !\in_array($value, [self::NON_DEFAULT, self::ADMIN], true)) {
            throw new BadRequestHttpException('Unknown roles filter');
        }

        return new self($value);
    }

    public function filter(QueryBuilder $qb): QueryBuilder
    {
        // Matched on the stored roles, so ROLE_SUPERADMIN counts as admin but a role inherited through the hierarchy does not
        return match ($this->value) {
            self::NON_DEFAULT => $qb->andWhere("JSON_EXTRACT(u.roles, '$[0]') IS NOT NULL"),
            self::ADMIN => $qb->andWhere("(JSON_CONTAINS(u.roles, '\"ROLE_ADMIN\"') = 1 OR JSON_CONTAINS(u.roles, '\"ROLE_SUPERADMIN\"') = 1)"),
            default => $qb,
        };
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getSelectedValue(): string
    {
        return $this->value;
    }
}
