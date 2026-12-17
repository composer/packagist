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

namespace App\Tests\Security;

use App\Security\Voter\AdvancedAccountProtectionVoter;
use Composer\Pcre\Preg;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Every action is sensitive under Advanced Account Protection unless marked otherwise, which only
 * holds if every route that can change something is authorized through an action attribute.
 */
class ActionCoverageTest extends KernelTestCase
{
    /**
     * What a route grants to say it needs no signed-in website account. Only read on the method, as a
     * class-wide one would also classify every route added to the class later.
     */
    private const array PUBLIC_ATTRIBUTES = ['PUBLIC_ACCESS', 'IS_AUTHENTICATED_2FA_IN_PROGRESS'];

    /**
     * Routes that authenticate otherwise. #[IsGranted('PUBLIC_ACCESS')] would load the session on
     * these, as only access_control skips that for PUBLIC_ACCESS.
     */
    private const array AUTHENTICATED_OTHERWISE = [
        'track_download_batch', 'internal_update_metadata',
    ];

    /**
     * Routes that accept any method but only show something.
     */
    private const array VIEWS = [
        'home', 'search_web', 'browse', 'browse_popular', 'browse_extensions', 'feeds', 'sponsor', 'sponsors_redirect',
        'my_profile', 'user_profile', 'user_packages', 'user_packages_json',
        'allPackages', 'view_vendor', 'view_package_advisories', 'view_package_dependents', 'view_package_suggesters',
        'view_package_stats', 'view_package_php_stats', 'version_php_stats', 'package_stats', 'major_version_stats', 'version_stats',
        'view_package_filter_lists', 'security_advisories', 'view_advisory',
    ];

    /**
     * Routes that authorize in the controller, with an action that is never sensitive.
     */
    private const array AUTHORIZED_IN_CONTROLLER = [
        // anyone signed in may request an update of a package not updated recently, see PackageActions::Update
        'update_package',
    ];

    public function testEveryRouteThatCanChangeSomethingIsAuthorizedThroughAnAction(): void
    {
        $unguarded = [];
        foreach ($this->appRoutes() as $name => [$path, $methods, $controller]) {
            if (str_starts_with($path, '/api/')) {
                // API tokens are not affected by Advanced Account Protection
                continue;
            }
            if ($methods !== [] && array_diff($methods, ['GET', 'HEAD']) === []) {
                continue;
            }
            if (\in_array($name, [...self::AUTHENTICATED_OTHERWISE, ...self::VIEWS, ...self::AUTHORIZED_IN_CONTROLLER], true) || $this->isPublic($controller)) {
                continue;
            }
            if (!$this->authorizesAnAction($controller)) {
                $unguarded[] = $name.' ('.($methods === [] ? 'ANY' : implode('|', $methods)).' '.$path.')';
            }
        }

        self::assertSame([], $unguarded, 'Authorize these routes with an action attribute (#[IsGranted] or denyAccessUnlessGranted), mark them #[IsGranted(\'PUBLIC_ACCESS\')], or classify them in '.self::class);
    }

    public function testClassifiedRoutesExistAndAreNotAuthorizedThroughAnAction(): void
    {
        $routes = $this->appRoutes();
        foreach ([...self::AUTHENTICATED_OTHERWISE, ...self::VIEWS] as $name) {
            self::assertArrayHasKey($name, $routes, $name.' no longer exists');
            self::assertFalse($this->authorizesAnAction($routes[$name][2]), $name.' is authorized through an action, remove it from the list');
            self::assertFalse($this->isPublic($routes[$name][2]), $name.' is marked public, remove it from the list');
        }
        foreach (self::AUTHORIZED_IN_CONTROLLER as $name) {
            self::assertArrayHasKey($name, $routes, $name.' no longer exists');
        }
    }

    /**
     * @return array<string, array{string, list<string>, \ReflectionMethod}>
     */
    private function appRoutes(): array
    {
        $routes = [];
        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            if (!\is_string($controller) || !str_starts_with($controller, 'App\\') || !str_contains($controller, '::')) {
                continue;
            }
            [$class, $method] = explode('::', $controller, 2);
            $routes[$name] = [$route->getPath(), $route->getMethods(), new \ReflectionMethod($class, $method)];
        }

        return $routes;
    }

    private function isPublic(\ReflectionMethod $method): bool
    {
        return array_any($method->getAttributes(IsGranted::class), static fn (\ReflectionAttribute $attribute): bool => \in_array($attribute->newInstance()->attribute, self::PUBLIC_ATTRIBUTES, true));
    }

    private function authorizesAnAction(\ReflectionMethod $method): bool
    {
        $attributes = [...$method->getDeclaringClass()->getAttributes(IsGranted::class), ...$method->getAttributes(IsGranted::class)];
        foreach ($attributes as $attribute) {
            $granted = $attribute->newInstance()->attribute;
            if (\is_string($granted) && AdvancedAccountProtectionVoter::isAction($granted)) {
                return true;
            }
        }

        $file = $method->getFileName();
        self::assertIsString($file);
        $source = implode('', \array_slice(file($file) ?: [], $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $enums = implode('|', array_map(static fn (string $enum): string => preg_quote(new \ReflectionClass($enum)->getShortName(), '{}'), AdvancedAccountProtectionVoter::ACTION_ENUMS));

        return Preg::isMatch('{denyAccessUnlessGranted\(\s*(?:'.$enums.')::\w+->value}', $source);
    }
}
