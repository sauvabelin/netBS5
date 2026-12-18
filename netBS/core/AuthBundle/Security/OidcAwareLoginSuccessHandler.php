<?php

declare(strict_types=1);

namespace NetBS\AuthBundle\Security;

use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\TwoFactor\TwoFactorReminder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

final class OidcAwareLoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    use TargetPathTrait;

    public function __construct(
        private readonly UrlGeneratorInterface $router,
        private readonly TwoFactorReminder $twoFactorReminder,
        private readonly string $defaultRoute,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $target = $this->target($request);

        // Holders of a sensitive role without 2FA see a reminder first, then go on to $target.
        $user = $token->getUser();
        if ($user instanceof BaseUser && $this->twoFactorReminder->applies($user)) {
            $request->getSession()->set(TwoFactorReminder::TARGET_KEY, $target);

            return new RedirectResponse($this->router->generate(TwoFactorReminder::ROUTE));
        }

        return new RedirectResponse($target);
    }

    private function target(Request $request): string
    {
        $session = $request->getSession();

        $loginChallenge = OidcLoginChallenge::fromRequest($request);
        if ($loginChallenge !== null) {
            $this->removeTargetPath($session, 'oidc');
            return $this->router->generate('oidc_login', OidcLoginChallenge::routeParameters($loginChallenge));
        }

        foreach (['oidc', 'netbs'] as $firewall) {
            $target = $this->getTargetPath($session, $firewall);
            if ($target !== null && $target !== '') {
                $this->removeTargetPath($session, $firewall);
                return $target;
            }
        }

        return $this->router->generate($this->defaultRoute);
    }
}
