<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Only the logout button logs someone out: not a link, a hover or another site. */
final class LogoutTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'Logout-2027!';
    private const URL      = '/netBS/secure/logout';
    private const ACCOUNT  = '/netBS/secure/user/my-account';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function login(bool $temporaryPassword = false, bool $emailCode = false, bool $rememberMe = false): void
    {
        $user = $this->persistUser($this->client, 'logout-user', 'logout-user@example.test', self::PASSWORD, ['ROLE_USER']);
        $user->setNewPasswordRequired($temporaryPassword);
        if ($emailCode) {
            $user->markEmailVerified(new \DateTimeImmutable())->setEmailAuthEnabled(true);
        }
        $this->client->getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->passwordLogin($this->client, 'logout-user', self::PASSWORD, $rememberMe);
    }

    private function assertLoggedOut(): void
    {
        $this->client->request('GET', self::ACCOUNT);
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/secure/login', $this->client->getResponse()->headers->get('Location'));
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, string>}> */
    public static function requestsNotFromTheButton(): iterable
    {
        // What the button sends, from elsewhere: browsers say where a request comes from.
        $button = ['_csrf_token' => 'csrf-token'];

        yield 'link' => ['GET', [], []];
        yield 'form without a token' => ['POST', [], []];
        yield 'invented token' => ['POST', ['_csrf_token' => 'invented'], []];
        yield 'another site' => ['POST', $button, ['HTTP_SEC_FETCH_SITE' => 'cross-site']];
        yield 'another subdomain' => ['POST', $button, ['HTTP_SEC_FETCH_SITE' => 'same-site']];
        yield 'another site, old browser' => ['POST', $button, ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_REFERER' => 'https://example.test/']];
        yield 'link of another site' => ['GET', $button, ['HTTP_SEC_FETCH_SITE' => 'cross-site']];
    }

    /**
     * @dataProvider requestsNotFromTheButton
     *
     * @param array<string, string> $parameters
     * @param array<string, string> $server
     */
    public function test_anything_but_the_button_leaves_the_user_logged_in(string $method, array $parameters, array $server): void
    {
        $this->login();

        $this->client->request($method, self::URL, $parameters, server: $server);

        $this->assertResponseRedirects('/netBS/');
        $this->client->request('GET', self::ACCOUNT);
        $this->assertResponseIsSuccessful();
    }

    public function test_the_user_menu_logs_out(): void
    {
        $this->login();

        $this->logout($this->client);

        $this->assertLoggedOut();
    }

    public function test_the_first_login_page_logs_out(): void
    {
        $this->login(temporaryPassword: true);

        $crawler = $this->client->request('GET', '/netBS/secure/first-login');
        $this->client->submit($crawler->selectButton('Se déconnecter')->form());

        $this->assertLoggedOut();
    }

    public function test_the_two_factor_page_logs_out(): void
    {
        $this->login(emailCode: true);

        $crawler = $this->client->request('GET', '/netBS/secure/2fa');
        $this->client->submit($crawler->selectButton('Annuler et se déconnecter')->form());

        $this->assertLoggedOut();
    }

    /**
     * "Se souvenir" logs the user back in on the way: one click must still be enough.
     *
     * @testWith [false]
     *           [true]
     */
    public function test_the_button_works_on_a_page_left_open_after_the_session_ended(bool $rememberMe): void
    {
        $this->login(rememberMe: $rememberMe);
        $page = $this->client->request('GET', self::ACCOUNT);
        $cookies = $this->client->getCookieJar();
        foreach ($cookies->all() as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                $cookies->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
        $this->assertSame($rememberMe, $cookies->get('REMEMBERME', '/netBS') !== null);

        $this->client->submit($page->filter('form[action="/netBS/secure/logout"]')->form());

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/secure/login', $this->client->getResponse()->headers->get('Location'));
        $this->assertLoggedOut();
    }
}
