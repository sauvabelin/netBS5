<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;

/**
 * 2FA code attempts per user (limiter `two_factor_code`: 5 per 15 minutes).
 * Each attempt takes a token when it starts, before its code is checked, so
 * parallel posts cannot get more than 5 codes checked. A completed login gives
 * the tokens back (reset), so only wrong codes count in the end. The wrong code
 * that leaves none drops the half-logged-in session — back to the password
 * step — and while the window lasts every new attempt is refused the same way.
 */
final class TwoFactorAttemptLimiter
{
    public function __construct(
        #[Autowire(service: 'limiter.two_factor_code')]
        private readonly RateLimiterFactory $limiter,
        private readonly TokenStorageInterface $tokenStorage,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
    ) {}

    #[AsEventListener(event: TwoFactorAuthenticationEvents::ATTEMPT)]
    public function onAttempt(TwoFactorAuthenticationEvent $event): void
    {
        if (!$this->limiter->create($this->key($event))->consume(1)->isAccepted()) {
            // Caught by the firewall: FAILURE follows, which drops the session (onFailure).
            throw new TooManyLoginAttemptsAuthenticationException();
        }
    }

    /** The attempt was already counted by onAttempt(); only decide whether to drop the session. */
    #[AsEventListener(event: TwoFactorAuthenticationEvents::FAILURE)]
    public function onFailure(TwoFactorAuthenticationEvent $event): void
    {
        if ($this->limiter->create($this->key($event))->consume(0)->getRemainingTokens() > 0) {
            return;
        }

        $this->logger->info('two_factor.too_many_codes', ['username' => $this->key($event)]);
        $this->tokenStorage->setToken(null);
        $request = $event->getRequest();
        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }
    }

    #[AsEventListener(event: TwoFactorAuthenticationEvents::COMPLETE)]
    public function onComplete(TwoFactorAuthenticationEvent $event): void
    {
        $this->limiter->create($this->key($event))->reset();
    }

    private function key(TwoFactorAuthenticationEvent $event): string
    {
        return $event->getToken()->getUserIdentifier();
    }
}
