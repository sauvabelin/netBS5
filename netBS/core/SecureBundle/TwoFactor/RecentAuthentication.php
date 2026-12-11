<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Password typed in this session within the last 15 minutes", required before sensitive account
 * changes. Stamped by a password login (RecordRecentAuthenticationListener) or the
 * "Confirmez votre mot de passe" page; a remember-me session has no stamp, so it always confirms.
 */
final class RecentAuthentication
{
    public const SESSION_KEY = '_netbs.password_confirmed_at';
    public const WINDOW = 900;

    public const CONFIRM_ROUTE = 'netbs.secure.account.confirm_password';
    public const ACCOUNT_ROUTE = 'netbs.secure.user.account_page';

    public function __construct(
        private readonly RequestStack $requests,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public function stamp(): void
    {
        $this->requests->getSession()->set(self::SESSION_KEY, time());
    }

    public function isRecent(): bool
    {
        $request = $this->requests->getMainRequest();
        if ($request === null || !$request->hasSession()) {
            return false;
        }

        $at = $request->getSession()->get(self::SESSION_KEY);

        return \is_int($at) && time() - $at <= self::WINDOW;
    }

    /** Null when recent; otherwise a redirect to the confirmation page, coming back here after. */
    public function requireRecent(Request $request): ?RedirectResponse
    {
        if ($this->isRecent()) {
            return null;
        }

        // A POST target cannot be replayed by a redirect: those come back to the account page.
        $target = $request->isMethod('GET') ? $request->getRequestUri() : null;

        return new RedirectResponse($this->urls->generate(self::CONFIRM_ROUTE, array_filter(['target' => $target])));
    }

    /** A local netBS path, or the account page. */
    public function safeTarget(?string $target): string
    {
        if ($target !== null
            && str_starts_with($target, '/netBS/')
            && !str_starts_with($target, '//')
            && !str_contains($target, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $target) !== 1
        ) {
            return $target;
        }

        return $this->urls->generate(self::ACCOUNT_ROUTE);
    }
}
