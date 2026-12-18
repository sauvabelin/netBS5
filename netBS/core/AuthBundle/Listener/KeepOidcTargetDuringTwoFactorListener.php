<?php

declare(strict_types=1);

namespace NetBS\AuthBundle\Listener;

use NetBS\AuthBundle\Security\OidcLoginChallenge;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * An OIDC sign-in (login page carrying a `login_challenge`) by a 2FA user: the
 * password step stops at the code form, whose URL no longer carries the
 * challenge. Saving it as the oidc firewall's target path lets
 * OidcAwareLoginSuccessHandler, the code step's success handler too, send the
 * user back to Hydra once the code is accepted.
 */
#[AsEventListener(event: LoginSuccessEvent::class)]
final class KeepOidcTargetDuringTwoFactorListener
{
    use TargetPathTrait;

    public function __construct(private readonly UrlGeneratorInterface $router) {}

    public function __invoke(LoginSuccessEvent $event): void
    {
        if (!$event->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            return;
        }

        $request = $event->getRequest();
        $challenge = OidcLoginChallenge::fromRequest($request);
        if ($challenge === null || !$request->hasSession()) {
            return;
        }

        $this->saveTargetPath(
            $request->getSession(),
            'oidc',
            $this->router->generate('oidc_login', OidcLoginChallenge::routeParameters($challenge)),
        );
    }
}
