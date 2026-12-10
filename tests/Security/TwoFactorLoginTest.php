<?php

namespace App\Tests\Security;

use App\Entity\BSUser;
use App\Tests\Support\UserFactoryTrait;
use NetBS\SecureBundle\TwoFactor\BackupCodeManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorAttemptLimiter;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The code step after the password, for accounts that enabled a second factor.
 */
class TwoFactorLoginTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';
    private const NEW_PASSWORD = 'C0rrect-Horse-Battery-Staple!';

    public function test_half_logged_in_session_cannot_open_protected_pages(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-half', 'tfa-half@example.test', self::PASSWORD, ['ROLE_USER', 'ROLE_ADMIN']);
        $this->enableTotp($client, $user);

        $this->passwordLogin($client, 'tfa-half', self::PASSWORD);
        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));

        foreach (['/netBS/', '/netBS/secure/user/my-account', '/oidc-login?login_challenge=abc123'] as $url) {
            $client->request('GET', $url);
            $response = $client->getResponse();
            $this->assertNotSame(200, $response->getStatusCode(), $url);
            $this->assertTrue($response->isRedirect(), $url);
            $this->assertMatchesRegularExpression(
                '#/netBS/secure/(2fa|login)#',
                (string) $response->headers->get('Location'),
                $url,
            );
        }
    }

    public function test_totp_completes_login(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-totp', 'tfa-totp@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);

        $this->passwordLogin($client, 'tfa-totp', self::PASSWORD);
        $this->submitTwoFactorCode($client, $this->totpCode($secret));

        $this->assertResponseRedirects('/netBS/');
        $this->assertFullyLoggedIn($client);
    }

    public function test_email_code_completes_login(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-email', 'tfa-email@example.test', self::PASSWORD, ['ROLE_USER']);
        $user->markEmailVerified(new \DateTimeImmutable());
        $user->setEmailAuthEnabled(true);
        $client->getContainer()->get('doctrine.orm.entity_manager')->flush();

        $this->passwordLogin($client, 'tfa-email', self::PASSWORD);
        $client->enableProfiler();
        $crawler = $client->request('GET', '/netBS/secure/2fa');

        $this->assertEmailCount(1);
        $message = $this->getMailerMessage(0);
        $this->assertSame(['tfa-email@example.test'], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
        $this->assertSame(1, preg_match('/\b(\d{6})\b/', (string) $message->getTextBody(), $m));

        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[name="_auth_code"]')->count() > 0)
            ->form();
        $form['_auth_code'] = $m[1];
        $client->submit($form);

        $this->assertResponseRedirects('/netBS/');
        $this->assertFullyLoggedIn($client);
    }

    public function test_backup_code_works_once(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-backup', 'tfa-backup@example.test', self::PASSWORD, ['ROLE_USER']);
        $this->enableTotp($client, $user);
        $codes = $client->getContainer()->get(BackupCodeManager::class)->generate($user);
        $client->getContainer()->get('doctrine.orm.entity_manager')->flush();

        $this->passwordLogin($client, 'tfa-backup', self::PASSWORD);
        $this->submitTwoFactorCode($client, $codes[0]);
        $this->assertFullyLoggedIn($client);

        $client->request('GET', '/netBS/secure/logout');
        $this->passwordLogin($client, 'tfa-backup', self::PASSWORD);
        $this->submitTwoFactorCode($client, $codes[0]);

        $this->assertResponseRedirects('/netBS/secure/2fa');
        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));
    }

    public function test_trusted_browser_skips_code_until_revoked(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-trusted', 'tfa-trusted@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);

        $this->passwordLogin($client, 'tfa-trusted', self::PASSWORD);
        $this->submitTwoFactorCode($client, $this->totpCode($secret), trust: true);
        $this->assertFullyLoggedIn($client);

        $client->request('GET', '/netBS/secure/logout');
        $this->passwordLogin($client, 'tfa-trusted', self::PASSWORD);
        $this->assertFullyLoggedIn($client);

        $this->reloadUser($client, 'tfa-trusted')->bumpTrustedVersion();
        $client->getContainer()->get('doctrine.orm.entity_manager')->flush();

        $client->request('GET', '/netBS/secure/logout');
        $this->passwordLogin($client, 'tfa-trusted', self::PASSWORD);
        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));
    }

    public function test_remember_me_cookie_only_after_code_step(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-remember', 'tfa-remember@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);

        $crawler = $client->request('GET', '/netBS/secure/login');
        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[name="_username"]')->count() > 0)
            ->form();
        $form['_username'] = 'tfa-remember';
        $form['_password'] = self::PASSWORD;
        $form['_remember_me']->tick();
        $client->submit($form);

        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));
        $this->assertNull($client->getCookieJar()->get('REMEMBERME', '/netBS'));

        $this->submitTwoFactorCode($client, $this->totpCode($secret));

        $this->assertFullyLoggedIn($client);
        $this->assertNotNull($client->getCookieJar()->get('REMEMBERME', '/netBS'));
    }

    public function test_password_reset_keeps_2fa(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-reset', 'tfa-reset@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);

        // A trusted browser first: the reset must revoke it too.
        $this->passwordLogin($client, 'tfa-reset', self::PASSWORD);
        $this->submitTwoFactorCode($client, $this->totpCode($secret), trust: true);
        $this->assertFullyLoggedIn($client);
        $client->request('GET', '/netBS/secure/logout');

        $client->enableProfiler();
        $token = $this->requestResetAndExtractToken($client, 'tfa-reset');
        $client->request('GET', '/netBS/secure/reset-password/' . $token);
        $crawler = $client->followRedirect();
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['change_password[new_password][first]'] = self::NEW_PASSWORD;
        $form['change_password[new_password][second]'] = self::NEW_PASSWORD;
        $client->submit($form);
        $this->assertResponseRedirects('/netBS/secure/login');

        $this->passwordLogin($client, 'tfa-reset', self::NEW_PASSWORD);

        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));
    }

    public function test_five_wrong_codes_send_user_back_to_password_step(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-limit', 'tfa-limit@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);
        // The count outlives the run (see framework.yaml when@test): start from zero.
        $client->getContainer()->get('limiter.two_factor_code')->create('tfa-limit')->reset();

        $this->passwordLogin($client, 'tfa-limit', self::PASSWORD);
        // Kept for the last try: once the session is dropped there is no form left to fill.
        $csrf = $client->request('GET', '/netBS/secure/2fa')->filter('input[name="_csrf_token"]')->attr('value');
        $wrong = str_pad((string) (((int) $this->totpCode($secret) + 500000) % 1000000), 6, '0', STR_PAD_LEFT);
        for ($i = 0; $i < 5; $i++) {
            $this->submitTwoFactorCode($client, $wrong);
        }
        $client->request('POST', '/netBS/secure/2fa/check', ['_auth_code' => $this->totpCode($secret), '_csrf_token' => $csrf]);

        $this->assertNull($this->token($client));
        $client->request('GET', '/netBS/secure/2fa');
        $this->assertResponseRedirects('/netBS/secure/login');
    }

    public function test_oidc_login_resumes_after_code_step(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-oidc', 'tfa-oidc@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);

        $crawler = $client->request('GET', '/netBS/secure/login?login_challenge=abc123');
        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[name="_username"]')->count() > 0)
            ->form();
        $form['_username'] = 'tfa-oidc';
        $form['_password'] = self::PASSWORD;
        $client->submit($form);
        $this->assertInstanceOf(TwoFactorTokenInterface::class, $this->token($client));

        $this->submitTwoFactorCode($client, $this->totpCode($secret));

        $this->assertTrue($client->getResponse()->isRedirect());
        $this->assertStringStartsWith(
            '/oidc-login?login_challenge=abc123',
            (string) $client->getResponse()->headers->get('Location'),
        );
    }

    public function test_code_attempts_are_counted_before_the_code_is_checked(): void
    {
        // Parallel posts: each attempt must be counted when it starts, not when its failure is known.
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-parallel', 'tfa-parallel@example.test', self::PASSWORD, ['ROLE_USER']);
        $client->getContainer()->get('limiter.two_factor_code')->create('tfa-parallel')->reset();
        $limiter = $client->getContainer()->get(TwoFactorAttemptLimiter::class);
        $event = new TwoFactorAuthenticationEvent(new Request(), new UsernamePasswordToken($user, 'netbs'));

        for ($i = 0; $i < 5; $i++) {
            $limiter->onAttempt($event);
        }
        $this->expectException(TooManyLoginAttemptsAuthenticationException::class);
        $limiter->onAttempt($event);
    }

    public function test_correct_code_on_fifth_attempt_still_logs_in(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-fifth', 'tfa-fifth@example.test', self::PASSWORD, ['ROLE_USER']);
        $secret = $this->enableTotp($client, $user);
        $client->getContainer()->get('limiter.two_factor_code')->create('tfa-fifth')->reset();

        $this->passwordLogin($client, 'tfa-fifth', self::PASSWORD);
        $wrong = str_pad((string) (((int) $this->totpCode($secret) + 500000) % 1000000), 6, '0', STR_PAD_LEFT);
        for ($i = 0; $i < 4; $i++) {
            $this->submitTwoFactorCode($client, $wrong);
        }
        $this->submitTwoFactorCode($client, $this->totpCode($secret));

        $this->assertFullyLoggedIn($client);
    }

    public function test_temporary_password_account_gets_code_step_then_first_login(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'tfa-firstlogin', 'tfa-firstlogin@example.test', self::PASSWORD, ['ROLE_USER']);
        $user->setNewPasswordRequired(true);
        $secret = $this->enableTotp($client, $user);

        $this->passwordLogin($client, 'tfa-firstlogin', self::PASSWORD);
        $client->request('GET', '/netBS/secure/2fa');
        $this->assertResponseIsSuccessful();

        $this->submitTwoFactorCode($client, $this->totpCode($secret));
        $this->assertNotInstanceOf(TwoFactorTokenInterface::class, $this->token($client));
        $client->followRedirect();
        $this->assertResponseRedirects('/netBS/secure/first-login');
    }

    private function token(KernelBrowser $client): mixed
    {
        return $client->getContainer()->get('security.token_storage')->getToken();
    }

    private function assertFullyLoggedIn(KernelBrowser $client): void
    {
        $token = $this->token($client);
        $this->assertNotNull($token);
        $this->assertNotInstanceOf(TwoFactorTokenInterface::class, $token);
        $this->assertInstanceOf(BSUser::class, $token->getUser());

        $client->request('GET', '/netBS/');
        $this->assertResponseIsSuccessful();
    }
}
