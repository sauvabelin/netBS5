<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\LogoutException;

/**
 * A logout that did not come from our own button: an old bookmark, or another site.
 * The home page asks for a login if the session is over, and otherwise shows the logout button.
 * Before the firewall's own listener, which answers with a bare 403.
 */
#[AsEventListener(priority: 10)]
final class StaleLogoutListener
{
    public function __construct(private readonly UrlGeneratorInterface $urls)
    {
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if ($event->getThrowable() instanceof LogoutException) {
            $event->setResponse(new RedirectResponse($this->urls->generate('netbs.core.home.dashboard')));
        }
    }
}
