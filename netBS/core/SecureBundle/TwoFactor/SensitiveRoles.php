<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use NetBS\CoreBundle\Service\ParameterManager;
use NetBS\CoreBundle\Settings\SettingDefinition;
use NetBS\SecureBundle\Mapping\BaseUser;

/**
 * The roles admins marked as sensitive (setting `security.sensitive_roles`, Paramètres page):
 * the access audit lists who holds them, and their holders are urged to turn on 2FA.
 */
class SensitiveRoles
{
    public const NAMESPACE = 'security';
    public const KEY       = 'sensitive_roles';

    /** Used until an admin saves the setting. */
    public const DEFAULT = [
        'ROLE_ADMIN',
        'ROLE_COMMANDANT',
        'ROLE_QM',
        'ROLE_SG',
        'ROLE_TRESORIER',
        'ROLE_APMBS',
        'ROLE_MAILING',
        'ROLE_READ_EVERYWHERE',
        'ROLE_CREATE_EVERYWHERE',
        'ROLE_UPDATE_EVERYWHERE',
        'ROLE_DELETE_EVERYWHERE',
        'ROLE_NEXTCLOUD_ADMIN',
        'ROLE_WIKI_ADMIN',
    ];

    public function __construct(private readonly ParameterManager $parameters)
    {
    }

    /** @return list<string> role names */
    public function names(): array
    {
        return SettingDefinition::splitList($this->parameters->getValue(self::NAMESPACE, self::KEY));
    }

    /**
     * The sensitive roles the user holds, directly, through a role above it in the tree,
     * or through a fonction.
     *
     * @return list<string>
     */
    public function heldBy(BaseUser $user): array
    {
        $held = array_map(fn($role) => $role->getRole(), $user->getAllRoles());

        return array_values(array_intersect($this->names(), $held));
    }
}
