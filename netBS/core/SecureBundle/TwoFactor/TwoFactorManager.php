<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\Mapping\BaseUser;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Email\Generator\CodeGeneratorInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\ReusedTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Every change to a user's 2FA state: enrollment, disabling, backup codes, trusted
 * browsers, admin reset. Each change is flushed, logged and notified by email.
 * Callers check re-authentication (RecentAuthentication) before calling.
 */
final class TwoFactorManager
{
    public function __construct(
        private readonly TotpAuthenticatorInterface $totp,
        private readonly CodeGeneratorInterface $emailCodes,
        private readonly BackupCodeManager $backupCodes,
        private readonly SecurityMailer $mailer,
        private readonly TwoFactorStatus $status,
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
    ) {}

    /** New secret, stored but not active until confirmTotp(). */
    public function startTotpEnrollment(BaseUser $user): string
    {
        if ($user->isTotpAuthenticationEnabled()) {
            throw new \LogicException('TOTP is already active; disable it before enrolling again.');
        }

        $secret = $this->totp->generateSecret();
        $user->setTotpSecret($secret);
        $this->em->flush();
        $this->log('totp_enrollment_started', $user);

        return $secret;
    }

    public function totpQrContent(BaseUser $user): string
    {
        return $this->totp->getQRContent($user);
    }

    public function confirmTotp(BaseUser $user, string $code): bool
    {
        if ($user->getTotpAuthenticationConfiguration() === null || $user->isTotpAuthenticationEnabled()) {
            return false;
        }
        try {
            if (!$this->totp->checkCode($user, $code)) {
                return false;
            }
        } catch (ReusedTwoFactorCodeException) {
            // The code-reuse cache saw this code already: same as a wrong code.
            return false;
        }

        $user->confirmTotp(new \DateTimeImmutable());
        $this->em->flush();
        $this->log('totp_enabled', $user);
        $this->mailer->sendNotice($user, SecurityMailer::TOTP_ENABLED);

        return true;
    }

    /** Sends a code to the verified account email (scheb's generator stores it and mails it). */
    public function startEmailEnrollment(BaseUser $user): bool
    {
        if (!$user->isEmailVerified()) {
            return false;
        }

        $this->emailCodes->generateAndSend($user);
        $this->em->flush();
        $this->log('email_enrollment_started', $user);

        return true;
    }

    public function confirmEmail(BaseUser $user, string $code): bool
    {
        $expected = $user->getEmailAuthCode();
        if ($expected === null || !$user->isEmailVerified() || !hash_equals($expected, trim($code))) {
            return false;
        }

        $user->setEmailAuthEnabled(true);
        $user->clearEmailAuthCode();
        $this->em->flush();
        $this->log('email_enabled', $user);
        $this->mailer->sendNotice($user, SecurityMailer::EMAIL_ENABLED);

        return true;
    }

    public function needsBackupCodes(BaseUser $user): bool
    {
        return $this->status->isActive($user) && $user->getBackupCodeHashes() === [];
    }

    /** @return string[] the plain codes, shown once */
    public function regenerateBackupCodes(BaseUser $user, bool $notify = true): array
    {
        $codes = $this->backupCodes->generate($user);
        $this->em->flush();
        $this->log('backup_codes_regenerated', $user);
        if ($notify) {
            $this->mailer->sendNotice($user, SecurityMailer::BACKUP_REGENERATED);
        }

        return $codes;
    }

    public function disableTotp(BaseUser $user): void
    {
        $wasEnabled = $user->isTotpAuthenticationEnabled();
        $user->disableTotp();
        $this->afterMethodRemoved($user);
        $this->em->flush();
        $this->log('totp_disabled', $user);
        if ($wasEnabled) {
            $this->mailer->sendNotice($user, SecurityMailer::TOTP_DISABLED);
        }
    }

    public function disableEmail(BaseUser $user): void
    {
        $wasEnabled = $user->isEmailAuthEnabled();
        $user->setEmailAuthEnabled(false);
        $user->clearEmailAuthCode();
        $this->afterMethodRemoved($user);
        $this->em->flush();
        $this->log('email_disabled', $user);
        if ($wasEnabled) {
            $this->mailer->sendNotice($user, SecurityMailer::EMAIL_DISABLED);
        }
    }

    public function revokeTrustedBrowsers(BaseUser $user): void
    {
        $user->bumpTrustedVersion();
        $this->em->flush();
        $this->log('trusted_browsers_revoked', $user);
    }

    public function adminReset(BaseUser $target, BaseUser $admin): void
    {
        $this->resetEverything($target);
        $this->em->flush();
        $this->log('admin_reset', $target, $admin);
        $this->mailer->sendNotice($target, SecurityMailer::ADMIN_RESET);
    }

    /**
     * Called after an admin saved a user's account with a different email ($user already holds
     * the new one). The new address is unverified, so the email method goes off; if that was the
     * last method, this is an admin 2FA reset. The user is told at the old address.
     */
    public function onAdminEmailChange(BaseUser $user, ?string $oldEmail, BaseUser $admin): void
    {
        $this->onUnverifiedEmailChange($user, $oldEmail, $admin, 'admin_email_change');
    }

    /**
     * Same rule for the address typed on the first-login page (temporary password set by an
     * admin): it is not proven yet, so it gets no email codes until verified.
     */
    public function onFirstLoginEmailChange(BaseUser $user, ?string $oldEmail): void
    {
        $this->onUnverifiedEmailChange($user, $oldEmail, $user, 'first_login_email_change');
    }

    private function onUnverifiedEmailChange(BaseUser $user, ?string $oldEmail, BaseUser $actor, string $action): void
    {
        $oldEmail = ($oldEmail === null || $oldEmail === '') ? null : $oldEmail;
        $newEmail = ($user->getEmail() === null || $user->getEmail() === '') ? null : $user->getEmail();
        if ($oldEmail === $newEmail) {
            return;
        }

        $hadEmailMethod = $oldEmail !== null && $user->getEmailVerifiedAt() !== null && $user->isEmailAuthSwitchedOn();

        $user->markEmailUnverified();
        $user->setPendingEmail(null);
        $user->setEmailAuthEnabled(false);
        $user->clearEmailAuthCode();

        // The email method was the last one: treated exactly like an admin 2FA reset.
        $reset = $hadEmailMethod && !$this->status->isActive($user);
        if ($reset) {
            $this->resetEverything($user);
        }
        $this->em->flush();
        $this->log($reset ? 'admin_reset' : $action, $user, $actor);

        if ($oldEmail !== null) {
            $this->mailer->sendNotice(
                $user,
                $reset ? SecurityMailer::ADMIN_RESET : SecurityMailer::EMAIL_CHANGED,
                $oldEmail,
            );
        }
    }

    private function afterMethodRemoved(BaseUser $user): void
    {
        if (!$this->status->isActive($user)) {
            $user->setBackupCodeHashes([]);
            $user->bumpTrustedVersion();
        }
    }

    private function resetEverything(BaseUser $user): void
    {
        $user->disableTotp();
        $user->setEmailAuthEnabled(false);
        $user->clearEmailAuthCode();
        $user->setBackupCodeHashes([]);
        $user->bumpTrustedVersion();
    }

    private function log(string $action, BaseUser $user, ?BaseUser $actor = null): void
    {
        $actor ??= $this->security->getUser();
        $this->logger->info('two_factor.' . $action, [
            'user_id' => $user->getId(),
            'actor_id' => $actor instanceof BaseUser ? $actor->getId() : null,
        ]);
    }
}
