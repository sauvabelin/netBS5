<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\Event\PasswordResetCompletedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A password reset keeps 2FA on but forgets every trusted browser, so the next
 * login asks for a code even on a browser that was trusted.
 */
#[AsEventListener(event: PasswordResetCompletedEvent::class)]
final class ResetTrustOnPasswordResetListener
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    public function __invoke(PasswordResetCompletedEvent $event): void
    {
        $event->getUser()->bumpTrustedVersion();
        $this->em->flush();
    }
}
