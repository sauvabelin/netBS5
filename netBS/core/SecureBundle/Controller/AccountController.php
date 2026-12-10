<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Controller;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use NetBS\SecureBundle\Event\UserPasswordChangeEvent;
use NetBS\SecureBundle\Form\ChangePasswordType;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\Model\ChangePassword;
use NetBS\SecureBundle\Service\UserManager;
use NetBS\SecureBundle\TwoFactor\RecentAuthentication;
use NetBS\SecureBundle\TwoFactor\TwoFactorManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorStatus;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Annotation\Route;

/**
 * "Mon compte": an overview of the account's security, and one small flow per action.
 * Every action that changes the account's security first requires a recent password
 * ({@see RecentAuthentication}).
 */
class AccountController extends AbstractController
{
    /**
     * Freshly generated backup codes, kept in the session until the user ticks
     * "J'ai enregistré ces codes". While set, the overview sends the user back to them.
     */
    public const BACKUP_CODES_PENDING = '_netbs.backup_codes_pending';

    private const BACKUP_ROUTE = 'netbs.secure.account.backup_codes';
    private const EXPIRED = 'Le formulaire a expiré, veuillez réessayer.';
    private const THROTTLED = 'Trop de tentatives. Réessayez dans quelques minutes.';

    public function __construct(
        private readonly RecentAuthentication $recent,
        private readonly TwoFactorManager $twoFactor,
        private readonly TwoFactorStatus $status,
        #[Autowire(service: 'limiter.two_factor_enroll')]
        private readonly RateLimiterFactory $enrollLimiter,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/user/my-account', name: RecentAuthentication::ACCOUNT_ROUTE, methods: ['GET'])]
    public function overview(Request $request): Response
    {
        if ($request->getSession()->has(self::BACKUP_CODES_PENDING)) {
            return $this->redirectToRoute(self::BACKUP_ROUTE);
        }
        $user = $this->currentUser();

        return $this->render('@NetBSSecure/account/overview.html.twig', [
            'user' => $user,
            'active' => $this->status->isActive($user),
            'totp_enabled' => $user->isTotpAuthenticationEnabled(),
            'email_enabled' => $user->isEmailAuthEnabled(),
            'remaining_codes' => $this->status->remainingBackupCodes($user),
        ]);
    }

    #[Route('/user/my-account/mot-de-passe', name: 'netbs.secure.account.password', methods: ['GET', 'POST'])]
    public function changePassword(
        Request $request,
        UserManager $manager,
        EventDispatcherInterface $dispatcher,
        UserPasswordHasherInterface $hasher,
    ): Response {
        if ($redirect = $this->recent->requireRecent($request)) {
            return $redirect;
        }
        $user = $this->currentUser();
        $changePassword = new ChangePassword();
        $form = $this->createForm(ChangePasswordType::class, $changePassword);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $newPassword = $changePassword->getNewPassword();
            $user->setPassword($hasher->hashPassword($user, $newPassword));
            // Stamp the change so SessionInvalidationListener logs out the user's
            // other sessions (and invalidates the old remember-me cookie).
            $user->setPasswordChangedAt(new \DateTimeImmutable());
            $manager->updateUser($user);

            $dispatcher->dispatch(new UserPasswordChangeEvent($user, $newPassword), UserPasswordChangeEvent::NAME);

            $this->addFlash('success', 'Mot de passe changé avec succès!');

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        return $this->render('@NetBSSecure/account/password.html.twig', [
            'form' => $form->createView(),
            'username' => $user->getLoginUsername() ?? $user->getUserIdentifier(),
        ], new Response('', $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/user/my-account/2fa/application', name: 'netbs.secure.account.totp_enroll', methods: ['GET', 'POST'])]
    public function enrollTotp(Request $request): Response
    {
        if ($redirect = $this->recent->requireRecent($request)) {
            return $redirect;
        }
        $user = $this->currentUser();
        if ($user->isTotpAuthenticationEnabled()) {
            $this->addFlash('info', "L'application d'authentification est déjà activée.");

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('totp_enroll', (string) $request->request->get('_token'))) {
                $error = self::EXPIRED;
            } elseif (!$this->consumeAttempt('totp', $user)) {
                $error = self::THROTTLED;
            } elseif ($this->twoFactor->confirmTotp($user, $this->typedCode($request))) {
                return $this->afterMethodEnabled($request, $user, "L'application d'authentification est activée.");
            } else {
                $error = 'Code incorrect. Vérifiez l\'heure de votre téléphone et réessayez.';
            }
        } else {
            // A new secret each time the page is opened; it only becomes active once a code is confirmed.
            $this->twoFactor->startTotpEnrollment($user);
        }

        if ($user->getTotpAuthenticationConfiguration() === null) {
            // Nothing to confirm against (e.g. the enrollment was started elsewhere and cancelled).
            return $this->redirectToRoute('netbs.secure.account.totp_enroll');
        }

        $qr = (new Builder(writer: new SvgWriter(), data: $this->twoFactor->totpQrContent($user), size: 220, margin: 8))
            ->build()
            ->getDataUri();

        return $this->render('@NetBSSecure/account/totp_enroll.html.twig', [
            'qr' => $qr,
            'secret' => $user->getTotpAuthenticationConfiguration()->getSecret(),
            'error' => $error,
        ], new Response('', $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/user/my-account/2fa/email', name: 'netbs.secure.account.email_enroll', methods: ['GET', 'POST'])]
    public function enrollEmail(Request $request): Response
    {
        if ($redirect = $this->recent->requireRecent($request)) {
            return $redirect;
        }
        $user = $this->currentUser();
        if ($user->isEmailAuthEnabled()) {
            $this->addFlash('info', 'Les codes par email sont déjà activés.');

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }
        if (!$user->isEmailVerified()) {
            $this->addFlash('warning', "Vérifiez d'abord l'adresse email de votre compte.");

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            $action = (string) $request->request->get('action');
            if (!$this->isCsrfTokenValid('email_enroll', (string) $request->request->get('_token'))) {
                $error = self::EXPIRED;
            } elseif ($action === 'envoyer') {
                if (!$this->consumeAttempt('email-send', $user)) {
                    $error = self::THROTTLED;
                } elseif ($this->twoFactor->startEmailEnrollment($user)) {
                    $this->addFlash('success', 'Un code a été envoyé à ' . $user->getEmail() . '.');

                    return $this->redirectToRoute('netbs.secure.account.email_enroll');
                }
            } elseif (!$this->consumeAttempt('email', $user)) {
                $error = self::THROTTLED;
            } elseif ($this->twoFactor->confirmEmail($user, $this->typedCode($request))) {
                return $this->afterMethodEnabled($request, $user, 'Les codes par email sont activés.');
            } else {
                $error = 'Code incorrect ou expiré.';
            }
        }

        return $this->render('@NetBSSecure/account/email_enroll.html.twig', [
            'user' => $user,
            'code_sent' => $user->getEmailAuthCode() !== null,
            'error' => $error,
        ], new Response('', $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/user/my-account/2fa/codes-de-secours', name: self::BACKUP_ROUTE, methods: ['GET', 'POST'])]
    public function backupCodes(Request $request): Response
    {
        $session = $request->getSession();
        $user = $this->currentUser();

        if ($request->isMethod('POST') && $request->request->get('action') === 'regenerer') {
            if ($redirect = $this->recent->requireRecent($request)) {
                return $redirect;
            }
            if (!$this->isCsrfTokenValid('backup_codes_regenerate', (string) $request->request->get('_token'))) {
                $this->addFlash('danger', self::EXPIRED);

                return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
            }
            if (!$this->status->isActive($user)) {
                return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
            }
            $session->set(self::BACKUP_CODES_PENDING, $this->twoFactor->regenerateBackupCodes($user));

            return $this->redirectToRoute(self::BACKUP_ROUTE);
        }

        $codes = $session->get(self::BACKUP_CODES_PENDING);
        if (!\is_array($codes) || $codes === []) {
            $session->remove(self::BACKUP_CODES_PENDING);

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            // Acknowledging changes nothing on the account; it only lets the user leave this page.
            if (!$this->isCsrfTokenValid('backup_codes_ack', (string) $request->request->get('_token'))) {
                $error = self::EXPIRED;
            } elseif (!$request->request->has('enregistre')) {
                $error = 'Cochez « J\'ai enregistré ces codes » pour terminer.';
            } else {
                $session->remove(self::BACKUP_CODES_PENDING);
                $this->addFlash('success', 'Validation en deux étapes configurée.');

                return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
            }
        } elseif ($request->query->has('telecharger')) {
            $response = new Response(
                "Codes de secours netBS — " . ($user->getLoginUsername() ?? $user->getUserIdentifier()) . "\n"
                . "Chaque code ne peut servir qu'une fois.\n\n"
                . implode("\n", $codes) . "\n",
            );
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->headers->set('Content-Disposition', 'attachment; filename="netbs-codes-de-secours.txt"');
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response = $this->render('@NetBSSecure/account/backup_codes.html.twig', [
            'codes' => $codes,
            'error' => $error,
        ], new Response('', $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/user/my-account/2fa/application/desactiver', name: 'netbs.secure.account.totp_disable', methods: ['POST'])]
    public function disableTotp(Request $request): Response
    {
        if ($response = $this->guardPost($request, 'totp_disable')) {
            return $response;
        }
        $this->twoFactor->disableTotp($this->currentUser());
        $this->addFlash('success', "L'application d'authentification est désactivée.");

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    #[Route('/user/my-account/2fa/email/desactiver', name: 'netbs.secure.account.email_disable', methods: ['POST'])]
    public function disableEmail(Request $request): Response
    {
        if ($response = $this->guardPost($request, 'email_disable')) {
            return $response;
        }
        $this->twoFactor->disableEmail($this->currentUser());
        $this->addFlash('success', 'Les codes par email sont désactivés.');

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    #[Route('/user/my-account/confirmer', name: RecentAuthentication::CONFIRM_ROUTE, methods: ['GET', 'POST'])]
    public function confirmPassword(
        Request $request,
        UserPasswordHasherInterface $hasher,
        #[Autowire(service: 'limiter.password_confirm')]
        RateLimiterFactory $limiter,
    ): Response {
        $user = $this->currentUser();
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('confirm_password', (string) $request->request->get('_csrf_token'))) {
                $error = self::EXPIRED;
            } elseif (!$limiter->create((string) $user->getId())->consume(1)->isAccepted()) {
                $this->logger->info('account.password_confirm_throttled', ['user_id' => $user->getId()]);
                $error = self::THROTTLED;
            } elseif (!$hasher->isPasswordValid($user, (string) $request->request->get('_password'))) {
                $error = 'Mot de passe incorrect.';
            } else {
                $this->recent->stamp();

                return $this->redirect($this->recent->safeTarget($request->query->get('target')));
            }
        }

        return $this->render('@NetBSSecure/account/confirm_password.html.twig', [
            'error' => $error,
            'username' => $user->getLoginUsername() ?? $user->getUserIdentifier(),
        ], new Response('', $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/user/my-account/navigateurs/revoquer', name: 'netbs.secure.account.revoke_trusted', methods: ['POST'])]
    public function revokeTrustedBrowsers(Request $request): Response
    {
        if ($response = $this->guardPost($request, 'revoke_trusted')) {
            return $response;
        }
        $this->twoFactor->revokeTrustedBrowsers($this->currentUser());
        $this->addFlash('success', 'Les navigateurs de confiance ont été révoqués.');

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    /** Re-authentication, then CSRF: null when the action may proceed. */
    private function guardPost(Request $request, string $tokenId): ?Response
    {
        if ($redirect = $this->recent->requireRecent($request)) {
            return $redirect;
        }
        if (!$this->isCsrfTokenValid($tokenId, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', self::EXPIRED);

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        return null;
    }

    /**
     * No lock-out: when the account has no backup codes yet, they are generated in the same
     * request that turned the method on, and the user is held on them until acknowledged.
     */
    private function afterMethodEnabled(Request $request, BaseUser $user, string $message): Response
    {
        $this->addFlash('success', $message);
        if ($this->twoFactor->needsBackupCodes($user)) {
            // The "method enabled" notice already went out; no second mail for the first codes.
            $request->getSession()->set(self::BACKUP_CODES_PENDING, $this->twoFactor->regenerateBackupCodes($user, false));

            return $this->redirectToRoute(self::BACKUP_ROUTE);
        }

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    /** The code as typed, without the spaces people put in when copying it. */
    private function typedCode(Request $request): string
    {
        return (string) preg_replace('/\s+/', '', (string) $request->request->get('code'));
    }

    private function consumeAttempt(string $kind, BaseUser $user): bool
    {
        if ($this->enrollLimiter->create($kind . '-' . $user->getId())->consume(1)->isAccepted()) {
            return true;
        }
        $this->logger->info('account.two_factor_enroll_throttled', ['user_id' => $user->getId(), 'kind' => $kind]);

        return false;
    }

    private function currentUser(): BaseUser
    {
        $user = $this->getUser();
        if (!$user instanceof BaseUser) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
