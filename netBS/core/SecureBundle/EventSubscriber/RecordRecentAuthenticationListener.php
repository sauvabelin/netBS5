<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\EventSubscriber;

use NetBS\SecureBundle\TwoFactor\RecentAuthentication;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Http\Authenticator\RememberMeAuthenticator;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A login where the password was typed counts as a recent authentication. Remember-me logins
 * do not; a password login waiting for its 2FA code is stamped when the code step completes.
 */
#[AsEventListener(event: LoginSuccessEvent::class)]
final class RecordRecentAuthenticationListener
{
    public function __construct(private readonly RecentAuthentication $recent) {}

    public function __invoke(LoginSuccessEvent $event): void
    {
        $token = $event->getAuthenticatedToken();
        if ($event->getAuthenticator() instanceof RememberMeAuthenticator
            || $token instanceof RememberMeToken
            || $token instanceof TwoFactorTokenInterface
        ) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession() || $request->attributes->getBoolean('_stateless')) {
            return;
        }

        $this->recent->stamp();
    }
}
