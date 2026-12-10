<?php

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Accounts hashed with the old salted sha512 move to bcrypt the next time they sign in.
 */
class PasswordHashUpgradeTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';

    public function test_legacy_hash_is_upgraded_to_bcrypt_on_login(): void
    {
        $client = static::createClient();
        $container = $client->getContainer();
        $user = $this->persistUser($client, 'hash-upgrade', 'hash-upgrade@example.test', self::PASSWORD, ['ROLE_USER']);

        $legacy = $container->get('security.password_hasher_factory');
        $this->assertInstanceOf(PasswordHasherFactoryInterface::class, $legacy);
        $user->setSalt('somesalt');
        $user->setPassword($legacy->getPasswordHasher('legacy_sha512')->hash(self::PASSWORD, 'somesalt'));
        $container->get('doctrine.orm.entity_manager')->flush();

        $this->passwordLogin($client, 'hash-upgrade', self::PASSWORD);
        $this->assertResponseRedirects();
        $this->assertStringNotContainsString('/secure/login', (string) $client->getResponse()->headers->get('Location'));

        $container->get('doctrine.orm.entity_manager')->clear();
        $fresh = $this->reloadUser($client, 'hash-upgrade');
        $this->assertTrue(str_starts_with($fresh->getPassword(), '$2y$'));
        $this->assertNull($fresh->getSalt());

        $client->request('GET', '/netBS/secure/logout');
        $this->passwordLogin($client, 'hash-upgrade', self::PASSWORD);
        $this->assertResponseRedirects();
        $this->assertStringNotContainsString('/secure/login', (string) $client->getResponse()->headers->get('Location'));
    }
}
