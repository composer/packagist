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

namespace App\HtmlSanitizer;

use Composer\Pcre\Preg;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Keeps only the classes css/github/markdown.css styles, so readmes cannot use the site's own classes
 */
class ReadmeClassSanitizer implements AttributeSanitizerInterface
{
    public function getSupportedAttributes(): ?array
    {
        return ['class'];
    }

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        $classes = array_filter(
            Preg::split('{\s+}', $value, -1, \PREG_SPLIT_NO_EMPTY),
            static fn (string $class): bool => Preg::isMatch('{^(?:pl-[a-z0-9]+|anchor|task-list-item|contains-task-list)$}', $class),
        );

        return $classes === [] ? null : implode(' ', $classes);
    }
}
