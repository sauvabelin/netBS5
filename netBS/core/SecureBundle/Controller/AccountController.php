<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Controller;

use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\TwoFactor\RecentAuthentication;
use NetBS\SecureBundle\TwoFactor\TwoFactorManager;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Annotation\Route;

/**
 * "Mon compte" actions that change the account's security. Each one first requires a
 * recent password ({@see RecentAuthentication}).
 */
class AccountController extends AbstractController
{
    public function __construct(
        private readonly RecentAuthentication $recent,
        private readonly TwoFactorManager $twoFactor,
    ) {}

    #[Route('/user/my-account/confirmer', name: RecentAuthentication::CONFIRM_ROUTE, methods: ['GET', 'POST'])]
    public function confirmPassword(
        Request $request,
        UserPasswordHasherInterface $hasher,
        #[Autowire(service: 'limiter.password_confirm')]
        RateLimiterFactory $limiter,
        #[Autowire(service: 'monolog.logger.security')]
        LoggerInterface $logger,
    ): Response {
        $user = $this->currentUser();
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('confirm_password', (string) $request->request->get('_csrf_token'))) {
                $error = 'Le formulaire a expiré, veuillez réessayer.';
            } elseif (!$limiter->create((string) $user->getId())->consume(1)->isAccepted()) {
                $logger->info('account.password_confirm_throttled', ['user_id' => $user->getId()]);
                $error = 'Trop de tentatives. Réessayez dans quelques minutes.';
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
        if ($redirect = $this->recent->requireRecent($request)) {
            return $redirect;
        }
        if (!$this->isCsrfTokenValid('revoke_trusted', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Le formulaire a expiré, veuillez réessayer.');

            return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
        }

        $this->twoFactor->revokeTrustedBrowsers($this->currentUser());
        $this->addFlash('success', 'Les navigateurs de confiance ont été révoqués.');

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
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
