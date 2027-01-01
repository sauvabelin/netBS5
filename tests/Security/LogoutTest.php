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

    private function login(bool $temporaryPassword = false, bool $emailCode = false): void
    {
        $user = $this->persistUser($this->client, 'logout-user', 'logout-user@example.test', self::PASSWORD, ['ROLE_USER']);
        $user->setNewPasswordRequired($temporaryPassword);
        if ($emailCode) {
            $user->markEmailVerified(new \DateTimeImmutable())->setEmailAuthEnabled(true);
        }
        $this->client->getContainer()->get('doctrine.orm.entity_manager')->flush();
        $this->passwordLogin($this->client, 'logout-user', self::PASSWORD);
    }

    private function assertLoggedOut(): void
    {
        $this->client->request('GET', self::ACCOUNT);
        $this->assertResponseRedirects();
        $this->assertStringContainsString('/secure/login', $this->client->getResponse()->headers->get('Location'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function requestsWithoutAToken(): iterable
    {
        yield 'link' => ['GET', []];
        yield 'form of another site' => ['POST', []];
        yield 'invented token' => ['POST', ['_csrf_token' => 'invented']];
    }

    /**
     * @dataProvider requestsWithoutAToken
     *
     * @param array<string, string> $parameters
     */
    public function test_a_request_without_a_token_leaves_the_user_logged_in(string $method, array $parameters): void
    {
        $this->login();

        $this->client->request($method, self::URL, $parameters);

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

    public function test_a_page_left_open_after_the_session_ended_leads_to_the_login(): void
    {
        $this->client->request('POST', self::URL, ['_csrf_token' => 'of-the-old-session']);

        $this->client->followRedirect();

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/secure/login', $this->client->getResponse()->headers->get('Location'));
    }
}
