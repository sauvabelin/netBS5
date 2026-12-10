<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RecentAuthenticationTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';
    private const ACCOUNT_PAGE = '/netBS/secure/user/my-account';
    private const CONFIRM_PAGE = '/netBS/secure/user/my-account/confirmer';
    private const GUARDED = '/netBS/secure/user/my-account/navigateurs/revoquer';

    public function test_remember_me_session_must_confirm(): void
    {
        $client = static::createClient();
        $this->persistUser($client, 'reauth-remember', 'reauth-remember@example.test', self::PASSWORD, ['ROLE_USER']);

        $crawler = $client->request('GET', '/netBS/secure/login');
        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[name="_username"]')->count() > 0)
            ->form();
        $form['_username'] = 'reauth-remember';
        $form['_password'] = self::PASSWORD;
        $form['_remember_me']->tick();
        $client->submit($form);
        $this->assertNotNull($client->getCookieJar()->get('REMEMBERME', '/netBS'));

        // A fresh password login is recent: the guarded action goes through.
        $this->submitRevokeForm($client);
        $this->assertResponseRedirects(self::ACCOUNT_PAGE);

        // Browser restarted: only the remember-me cookie is left.
        $this->dropSessionCookie($client);
        $client->request('POST', self::GUARDED);

        $this->assertTrue($client->getResponse()->isRedirect());
        $this->assertStringStartsWith(
            self::CONFIRM_PAGE,
            (string) $client->getResponse()->headers->get('Location'),
        );
    }

    public function test_confirm_rejects_external_target(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'reauth-target', 'reauth-target@example.test', self::PASSWORD, ['ROLE_USER']);
        $client->loginUser($user, 'netbs');

        foreach (['https://evil.test/', '//evil.test', '/\\evil.test'] as $target) {
            $crawler = $client->request('GET', self::CONFIRM_PAGE . '?target=' . rawurlencode($target));
            $form = $crawler->filter('form')
                ->reduce(fn ($f) => $f->filter('input[name="_password"]')->count() > 0)
                ->form();
            $form['_password'] = self::PASSWORD;
            $client->submit($form);

            $this->assertResponseRedirects(self::ACCOUNT_PAGE, null, $target);
        }
    }

    private function submitRevokeForm(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', self::ACCOUNT_PAGE);
        $client->submit($crawler->filter('form[action="' . self::GUARDED . '"]')->form());
    }

    private function dropSessionCookie(KernelBrowser $client): void
    {
        foreach ($client->getCookieJar()->all() as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                $client->getCookieJar()->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}
