<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use NetBS\SecureBundle\Mapping\BaseUser;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Mailer\AuthCodeMailerInterface;
use Scheb\TwoFactorBundle\Model\Email\TwoFactorInterface as EmailTwoFactorInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

/**
 * Every security mail (login codes, notices, verification links). Goes to the
 * account's own address only — never the membre fallback of getSendableEmail()
 * — and is silently skipped (logged) when the account has none.
 */
final class SecurityMailer implements AuthCodeMailerInterface
{
    public const TOTP_ENABLED = 'totp_enabled';
    public const TOTP_DISABLED = 'totp_disabled';
    public const EMAIL_ENABLED = 'email_enabled';
    public const EMAIL_DISABLED = 'email_disabled';
    public const BACKUP_REGENERATED = 'backup_regenerated';
    public const ADMIN_RESET = 'admin_reset';
    public const EMAIL_CHANGED = 'email_changed';

    /** Subject, then the sentence the mail says, per notice. */
    private const NOTICES = [
        self::TOTP_ENABLED => ["Application d'authentification activée", "L'application d'authentification a été activée sur votre compte netBS."],
        self::TOTP_DISABLED => ["Application d'authentification désactivée", "L'application d'authentification a été désactivée sur votre compte netBS."],
        self::EMAIL_ENABLED => ['Codes par email activés', 'Les codes de connexion par email ont été activés sur votre compte netBS.'],
        self::EMAIL_DISABLED => ['Codes par email désactivés', 'Les codes de connexion par email ont été désactivés sur votre compte netBS.'],
        self::BACKUP_REGENERATED => ['Nouveaux codes de secours', 'De nouveaux codes de secours ont été générés pour votre compte netBS ; les anciens ne fonctionnent plus.'],
        self::ADMIN_RESET => ['Validation en deux étapes réinitialisée', 'Un administrateur a réinitialisé la validation en deux étapes de votre compte netBS : elle est désactivée.'],
        self::EMAIL_CHANGED => ['Adresse email modifiée', "L'adresse email de votre compte netBS a été modifiée. Cette adresse-ci n'est plus utilisée."],
    ];

    public function __construct(
        private readonly MailerInterface $mailer,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
        #[Autowire('%env(default::MAILER_FROM)%')]
        private readonly ?string $fromAddress = null,
    ) {}

    public function sendAuthCode(EmailTwoFactorInterface $user): void
    {
        if (!$user instanceof BaseUser) {
            return;
        }

        $this->send($user, null, 'Votre code de connexion netBS', 'auth_code', [
            'code' => $user->getEmailAuthCode(),
            'validMinutes' => intdiv(BaseUser::EMAIL_AUTH_CODE_TTL, 60),
        ]);
    }

    public function sendNotice(BaseUser $user, string $notice, ?string $toAddress = null): void
    {
        if (!isset(self::NOTICES[$notice])) {
            throw new \InvalidArgumentException(sprintf('Unknown security notice "%s".', $notice));
        }
        // Only these go to the previous account address (the email just changed); the rest
        // always go to the current account address.
        $to = \in_array($notice, [self::EMAIL_CHANGED, self::ADMIN_RESET], true) ? $toAddress : null;

        [$subject, $sentence] = self::NOTICES[$notice];

        $this->send($user, $to, $subject, 'notice', ['sentence' => $sentence]);
    }

    public function sendVerificationLink(BaseUser $user, string $address, string $signedUrl): void
    {
        $this->send($user, $address, 'Confirmez votre adresse email netBS', 'verify_email', [
            'address' => $address,
            'signedUrl' => $signedUrl,
        ]);
    }

    /** @param array<string, mixed> $context */
    private function send(BaseUser $user, ?string $toAddress, string $subject, string $template, array $context): void
    {
        $recipient = $toAddress ?? $user->getAccountEmail();
        if ($recipient === null || $recipient === '') {
            $this->logger->info('security_mail.skipped', ['user_id' => $user->getId(), 'template' => $template]);

            return;
        }

        $email = (new TemplatedEmail())
            ->from(new Address($this->fromAddress ?? 'no-reply@netbs.localhost', 'netBS'))
            ->to(new Address($recipient, (string) $user))
            ->subject($subject)
            ->htmlTemplate("@NetBSSecure/email/security/$template.html.twig")
            ->textTemplate("@NetBSSecure/email/security/$template.txt.twig")
            ->context($context + ['user' => $user]);

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('security_mail.transport_failed', [
                'user_id' => $user->getId(),
                'template' => $template,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
