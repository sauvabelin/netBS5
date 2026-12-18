<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use NetBS\SecureBundle\TwoFactor\TwoFactorStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class TotpEnrollmentTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';
    private const ACCOUNT_PAGE = '/netBS/secure/user/my-account';
    private const ENROLL_PAGE = '/netBS/secure/user/my-account/2fa/application';
    private const BACKUP_PAGE = '/netBS/secure/user/my-account/2fa/codes-de-secours';

    /** No lock-out: TOTP turns on together with the backup codes, and the user cannot skip seeing them. */
    public function test_totp_enrollment_end_to_end(): void
    {
        $client = static::createClient();
        $this->persistUser($client, 'totp-enroll', 'totp-enroll@example.test', self::PASSWORD, ['ROLE_USER']);
        $this->passwordLogin($client, 'totp-enroll', self::PASSWORD);

        $crawler = $client->request('GET', self::ENROLL_PAGE);
        $this->assertResponseIsSuccessful();
        $secret = (string) $crawler->filter('[data-totp-secret]')->attr('data-totp-secret');
        $this->assertNotSame('', $secret);

        $form = $this->formWith($crawler, 'input[name="code"]');
        $form['code'] = $this->totpCode($secret);
        $client->submit($form);
        $this->assertResponseRedirects(self::BACKUP_PAGE);

        // Leaving for the overview before acknowledging the codes leads back to them.
        $client->request('GET', self::ACCOUNT_PAGE);
        $this->assertResponseRedirects(self::BACKUP_PAGE);

        $crawler = $client->request('GET', self::BACKUP_PAGE);
        $this->assertResponseIsSuccessful();
        $form = $this->formWith($crawler, 'input[name="enregistre"]');
        $form['enregistre']->tick();
        $client->submit($form);
        $this->assertResponseRedirects(self::ACCOUNT_PAGE);

        $client->request('GET', self::ACCOUNT_PAGE);
        $this->assertResponseIsSuccessful();

        $user = $this->reloadUser($client, 'totp-enroll');
        $this->assertTrue(static::getContainer()->get(TwoFactorStatus::class)->isActive($user));
        $this->assertTrue($user->isTotpAuthenticationEnabled());
        $this->assertCount(10, $user->getBackupCodeHashes());
    }

    private function formWith(Crawler $crawler, string $selector): \Symfony\Component\DomCrawler\Form
    {
        return $crawler->filter('form')->reduce(fn (Crawler $f) => $f->filter($selector)->count() > 0)->form();
    }
}
