<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use NetBS\SecureBundle\Mapping\BaseUser;

/**
 * The one place answering "does this user have 2FA active, and how?".
 * Enforcement (a later pass) adds "does this user need it?" next to it.
 */
final class TwoFactorStatus
{
    public function isActive(BaseUser $user): bool
    {
        return $this->methods($user) !== [];
    }

    /** @return list<'totp'|'email'> */
    public function methods(BaseUser $user): array
    {
        $methods = [];
        if ($user->isTotpAuthenticationEnabled()) {
            $methods[] = 'totp';
        }
        if ($user->isEmailAuthEnabled()) {
            $methods[] = 'email';
        }

        return $methods;
    }

    public function remainingBackupCodes(BaseUser $user): int
    {
        return \count($user->getBackupCodeHashes());
    }
}
