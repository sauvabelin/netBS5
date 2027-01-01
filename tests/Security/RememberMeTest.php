<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/** The cookie carries the permanent username, which may be the name someone else signs in with. */
final class RememberMeTest extends WebTestCase
{
    use UserFactoryTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $em->getConnection()->executeStatement("DELETE FROM sauvabelin_netbs_users WHERE username LIKE 'remember-%'");

        $this->persistUser($this->client, 'remember-me', plainPassword: 'Remember-2027!', roles: ['ROLE_USER'])->setLoginUsername('remember-login');
        $this->persistUser($this->client, 'remember-other', plainPassword: 'Remember-2027!', roles: ['ROLE_USER'])->setLoginUsername('remember-me');
        $em->flush();
    }

    private function rememberedCookie(): Cookie
    {
        $form = $this->client->request('GET', '/netBS/secure/login')->filter('form')->form();
        $form['_username'] = 'remember-login';
        $form['_password'] = 'Remember-2027!';
        $form['_remember_me']->tick();
        $this->client->submit($form);

        $cookie = $this->client->getCookieJar()->get('REMEMBERME', '/netBS');
        $this->assertNotNull($cookie);
        $this->client->restart(); // drops the session and its cookies

        return $cookie;
    }

    public function test_the_cookie_logs_its_owner_back_in(): void
    {
        $this->client->getCookieJar()->set($this->rememberedCookie());

        $this->client->request('GET', '/netBS/secure/user/my-account');

        $this->assertResponseIsSuccessful();
        $user = $this->client->getContainer()->get('security.token_storage')->getToken()->getUser();
        $this->assertSame('remember-me', $user->getUsername());
    }

    public function test_a_new_password_ends_it(): void
    {
        $cookie = $this->rememberedCookie();
        $this->reloadUser($this->client, 'remember-me')->setPassword('another-hash');
        $this->client->getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->client->getCookieJar()->set($cookie);

        $this->client->request('GET', '/netBS/secure/user/my-account');

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/secure/login', $this->client->getResponse()->headers->get('Location'));
    }
}
