<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\BSUser;
use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EmailVerificationTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';
    private const EDIT_PAGE = '/netBS/secure/user/my-account/email';

    public function test_email_change_switches_only_after_link(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'ev-change', 'ev-old@example.test', self::PASSWORD, ['ROLE_USER']);
        $user->markEmailVerified(new \DateTimeImmutable('-1 day'))->setEmailAuthEnabled(true);
        $client->getContainer()->get('doctrine.orm.entity_manager')->flush();
        $client->loginUser($user, 'netbs');

        $link = $this->requestChange($client, 'ev-new@example.test');

        $user = $this->reloadUser($client, 'ev-change');
        $this->assertSame('ev-old@example.test', $user->getEmail());
        $this->assertSame('ev-new@example.test', $user->getPendingEmail());

        $client->enableProfiler();
        $client->request('GET', $link);

        $user = $this->reloadUser($client, 'ev-change');
        $this->assertSame('ev-new@example.test', $user->getEmail());
        $this->assertNull($user->getPendingEmail());
        $this->assertTrue($user->isEmailVerified());
        $this->assertTrue($user->isEmailAuthEnabled());
        $this->assertEmailCount(1);
        $this->assertSame(['ev-old@example.test'], $this->recipients($this->getMailerMessage(0)));
    }

    public function test_tampered_link_rejected(): void
    {
        $client = static::createClient();
        $user = $this->persistUser($client, 'ev-tamper', 'ev-tamper-old@example.test', self::PASSWORD, ['ROLE_USER']);
        $client->loginUser($user, 'netbs');

        $link = $this->requestChange($client, 'ev-tamper-new@example.test');

        // Point the link at the current (unverified) address instead.
        $tampered = preg_replace('/([?&]a=)[^&]*/', '$1' . rawurlencode('ev-tamper-old@example.test'), $link);
        $this->assertNotSame($link, $tampered);
        $client->request('GET', $tampered);

        $user = $this->reloadUser($client, 'ev-tamper');
        $this->assertSame('ev-tamper-old@example.test', $user->getEmail());
        $this->assertFalse($user->isEmailVerified());
        $this->assertSame('ev-tamper-new@example.test', $user->getPendingEmail());
    }

    /** Confirms the password, submits the new address, returns the link mailed to it (path + query). */
    private function requestChange(KernelBrowser $client, string $newEmail): string
    {
        $client->request('GET', self::EDIT_PAGE);
        $this->assertTrue($client->getResponse()->isRedirect());
        $crawler = $client->followRedirect();
        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[name="_password"]')->count() > 0)
            ->form();
        $form['_password'] = self::PASSWORD;
        $client->submit($form);
        $this->assertResponseRedirects(self::EDIT_PAGE);

        $crawler = $client->followRedirect();
        $form = $crawler->filter('form')
            ->reduce(fn ($f) => $f->filter('input[type="email"]')->count() > 0)
            ->form();
        $form[$crawler->filter('form input[type="email"]')->attr('name')] = $newEmail;
        $client->enableProfiler();
        $client->submit($form);

        $this->assertEmailCount(1);
        $message = $this->getMailerMessage(0);
        $this->assertSame([$newEmail], $this->recipients($message));
        $this->assertSame(1, preg_match('#https?://[^/\s]+(/\S+/email/confirmer\?\S+)#', (string) $message->getTextBody(), $m));

        return $m[1];
    }

    private function recipients($message): array
    {
        return array_map(fn ($a) => $a->getAddress(), $message->getTo());
    }
}
