<?php

namespace NetBS\SecureBundle\Voter;

use NetBS\SecureBundle\Mapping\BaseUser;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter as RV;

class RoleVoter extends RV
{
    public function extractRoles(TokenInterface $token): array
    {
        // Roles come from the user, not the token: a login still waiting for its
        // 2FA code must not get them (the token itself carries none).
        if ($token instanceof TwoFactorTokenInterface) {
            return [];
        }

        $roles = $token->getUser() instanceof BaseUser ? $token->getUser()->getAllRoles() : [];
        return array_unique(array_map(function ($role) {
            return $role->getRole();
        }, $roles));
    }
}
