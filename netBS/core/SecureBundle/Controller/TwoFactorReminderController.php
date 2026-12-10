<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Controller;

use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\TwoFactor\RecentAuthentication;
use NetBS\SecureBundle\TwoFactor\SensitiveRoles;
use NetBS\SecureBundle\TwoFactor\TwoFactorReminder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** The reminder shown after login, see {@see TwoFactorReminder}. */
final class TwoFactorReminderController extends AbstractController
{
    public function __construct(
        private readonly TwoFactorReminder $reminder,
        private readonly SensitiveRoles $sensitiveRoles,
    ) {}

    #[Route('/user/my-account/2fa/rappel', name: TwoFactorReminder::ROUTE, methods: ['GET'])]
    public function show(Request $request, #[CurrentUser] BaseUser $user): Response
    {
        // 2FA turned on meanwhile (in the other tab): nothing to remind.
        if (!$this->reminder->applies($user)) {
            return $this->continue($request);
        }

        return $this->render('@NetBSSecure/two_factor/reminder.html.twig', [
            'roles'         => $this->sensitiveRoles->heldBy($user),
            'account_route' => RecentAuthentication::ACCOUNT_ROUTE,
            'continue_url'  => $this->generateUrl(TwoFactorReminder::CONTINUE_ROUTE),
        ]);
    }

    #[Route('/user/my-account/2fa/rappel/continuer', name: TwoFactorReminder::CONTINUE_ROUTE, methods: ['GET'])]
    public function continue(Request $request): RedirectResponse
    {
        // Set server-side by OidcAwareLoginSuccessHandler only, never from request input.
        $target = $request->getSession()->remove(TwoFactorReminder::TARGET_KEY);

        return is_string($target) && $target !== ''
            ? $this->redirect($target)
            : $this->redirectToRoute('netbs.core.home.dashboard');
    }
}
