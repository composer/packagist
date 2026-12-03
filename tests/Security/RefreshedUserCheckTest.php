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

use App\Entity\User;
use App\Entity\UserFreezeReason;
use App\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RefreshedUserCheckTest extends IntegrationTestCase
{
    public function testUntouchedAccountStaysLoggedIn(): void
    {
        $this->loginAndModify(null);

        $this->client->request('GET', '/profile/');
        $this->assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{\Closure(User): void}>
     */
    public static function provideDeactivations(): iterable
    {
        yield 'frozen' => [static fn (User $user) => $user->freeze(UserFreezeReason::Temporary)];
        yield 'disabled' => [static fn (User $user) => $user->setEnabled(false)];
    }

    /**
     * @param \Closure(User): void $deactivate
     */
    #[DataProvider('provideDeactivations')]
    public function testAccountDeactivatedDuringTheSessionIsLoggedOut(\Closure $deactivate): void
    {
        $this->loginAndModify($deactivate);

        $this->client->request('GET', '/profile/');
        $this->assertResponseRedirects('/login/');
    }

    /**
     * @param ?\Closure(User): void $modify
     */
    private function loginAndModify(?\Closure $modify): void
    {
        $user = self::createUser();
        $this->store($user);
        $this->client->loginUser($user);

        $this->client->request('GET', '/profile/');
        $this->assertResponseIsSuccessful();

        if ($modify) {
            $em = self::getEM();
            $managed = $em->getRepository(User::class)->find($user->getId());
            self::assertNotNull($managed);
            $modify($managed);
            $em->flush();
        }
    }
}
