<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use NetBS\CoreBundle\Service\ParameterManager;
use NetBS\SecureBundle\Mapping\BaseUser;

/**
 * At the end of every login, a holder of a sensitive role without 2FA is shown a reminder
 * before going on to where they were heading (netBS page or a service's OIDC sign-in).
 * 2FA is not mandatory: the reminder can always be skipped, and admins can turn it off.
 */
class TwoFactorReminder
{
    public const ROUTE          = 'netbs.secure.two_factor.reminder';
    public const CONTINUE_ROUTE = 'netbs.secure.two_factor.reminder_continue';
    public const TARGET_KEY     = '_netbs_2fa_reminder_target';

    /** Setting turning the reminder on ('on') or off ('off'), Paramètres page. */
    public const NAMESPACE = 'security';
    public const KEY       = 'two_factor_reminder';

    public function __construct(
        private readonly SensitiveRoles $sensitiveRoles,
        private readonly TwoFactorStatus $status,
        private readonly ParameterManager $parameters,
    ) {
    }

    public function applies(BaseUser $user): bool
    {
        return $this->rolesToRemind($user) !== [];
    }

    /** @return list<string> the sensitive roles held without 2FA; empty when no reminder is due */
    public function rolesToRemind(BaseUser $user): array
    {
        if ($this->status->isActive($user) || $this->parameters->getValue(self::NAMESPACE, self::KEY) === 'off') {
            return [];
        }

        return $this->sensitiveRoles->heldBy($user);
    }
}
