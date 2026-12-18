<?php

declare(strict_types=1);

namespace App\Tests\SecureBundle\TwoFactor;

use App\Entity\BSUser;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\TwoFactor\BackupCodeManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class TwoFactorManagerTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    public function test_disabling_last_method_clears_codes_and_trust(): void
    {
        $user = $this->user('tfm-last', 'tfm-last@example.test');
        $user->setTotpSecret('JBSWY3DPEHPK3PXP')->confirmTotp(new \DateTimeImmutable());
        $this->backupCodes()->generate($user);
        $this->em->flush();
        $trust = $user->getTrustedTokenVersion();

        $this->manager()->disableTotp($user);

        $this->assertFalse($this->status()->isActive($user));
        $this->assertSame(0, $this->status()->remainingBackupCodes($user));
        $this->assertSame($trust + 1, $user->getTrustedTokenVersion());
    }

    public function test_admin_email_change_resets_2fa_when_email_was_last_method(): void
    {
        $admin = $this->user('tfm-admin', 'tfm-admin@example.test');

        $user = $this->user('tfm-mail', 'tfm-old@example.test');
        $user->markEmailVerified(new \DateTimeImmutable())->setEmailAuthEnabled(true);
        $this->backupCodes()->generate($user);
        $this->em->flush();
        $trust = $user->getTrustedTokenVersion();

        $user->setEmail('tfm-new@example.test');
        $this->manager()->onAdminEmailChange($user, 'tfm-old@example.test', $admin);

        $this->assertFalse($this->status()->isActive($user));
        $this->assertSame(0, $this->status()->remainingBackupCodes($user));
        $this->assertSame($trust + 1, $user->getTrustedTokenVersion());
        $this->assertEmailCount(1);
        $this->assertSame(
            ['tfm-old@example.test'],
            array_map(fn ($a) => $a->getAddress(), $this->getMailerMessage(0)->getTo()),
        );

        // TOTP also on: TOTP stays, codes kept.
        $both = $this->user('tfm-both', 'tfm-both-old@example.test');
        $both->markEmailVerified(new \DateTimeImmutable())->setEmailAuthEnabled(true);
        $both->setTotpSecret('JBSWY3DPEHPK3PXP')->confirmTotp(new \DateTimeImmutable());
        $this->backupCodes()->generate($both);
        $this->em->flush();

        $both->setEmail('tfm-both-new@example.test');
        $this->manager()->onAdminEmailChange($both, 'tfm-both-old@example.test', $admin);

        $this->assertSame(['totp'], $this->status()->methods($both));
        $this->assertSame(BackupCodeManager::COUNT, $this->status()->remainingBackupCodes($both));
    }

    private function user(string $username, string $email): BSUser
    {
        $user = new BSUser();
        $user->setUsername($username);
        $user->setEmail($email);
        $user->setPassword('placeholder-hash');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function manager(): TwoFactorManager
    {
        return static::getContainer()->get(TwoFactorManager::class);
    }

    private function backupCodes(): BackupCodeManager
    {
        return static::getContainer()->get(BackupCodeManager::class);
    }

    private function status(): TwoFactorStatus
    {
        return new TwoFactorStatus();
    }
}
