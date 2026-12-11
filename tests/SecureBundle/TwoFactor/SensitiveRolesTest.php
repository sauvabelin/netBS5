<?php

declare(strict_types=1);

namespace App\Tests\SecureBundle\TwoFactor;

use App\Entity\BSUser;
use NetBS\CoreBundle\Service\ParameterManager;
use NetBS\SecureBundle\Entity\Role;
use NetBS\SecureBundle\TwoFactor\SensitiveRoles;
use NetBS\SecureBundle\TwoFactor\TwoFactorReminder;
use NetBS\SecureBundle\TwoFactor\TwoFactorStatus;
use PHPUnit\Framework\TestCase;

final class SensitiveRolesTest extends TestCase
{
    private function sensitiveRoles(string ...$names): SensitiveRoles
    {
        $parameters = $this->createMock(ParameterManager::class);
        $parameters->method('getList')->with(SensitiveRoles::NAMESPACE, SensitiveRoles::KEY)->willReturn($names);

        return new SensitiveRoles($parameters);
    }

    private function user(Role ...$roles): BSUser
    {
        $user = new BSUser();
        foreach ($roles as $role) {
            $user->addRole($role);
        }

        return $user;
    }

    public function test_a_role_above_a_sensitive_one_in_the_tree_counts(): void
    {
        $commandant = new Role('ROLE_COMMANDANT');
        $tresorier  = new Role('ROLE_TRESORIER');
        $commandant->addChild($tresorier);
        $tresorier->setParent($commandant);

        $sensitive = $this->sensitiveRoles('ROLE_TRESORIER', 'ROLE_WIKI_ADMIN');

        $this->assertSame(['ROLE_TRESORIER'], $sensitive->heldBy($this->user($commandant)));
        $this->assertSame([], $sensitive->heldBy($this->user(new Role('ROLE_USER'))));
    }

    public function test_reminder_only_for_sensitive_users_without_2fa(): void
    {
        $reminder = $this->reminder('on');

        $tresorier = $this->user(new Role('ROLE_TRESORIER'));
        $this->assertTrue($reminder->applies($tresorier));
        $this->assertFalse($reminder->applies($this->user(new Role('ROLE_USER'))));

        $tresorier->setEmail('t@example.org');
        $tresorier->markEmailVerified(new \DateTimeImmutable());
        $tresorier->setEmailAuthEnabled(true);
        $this->assertFalse($reminder->applies($tresorier));
    }

    public function test_reminder_can_be_turned_off(): void
    {
        $this->assertFalse($this->reminder('off')->applies($this->user(new Role('ROLE_TRESORIER'))));
    }

    private function reminder(string $setting): TwoFactorReminder
    {
        $parameters = $this->createMock(ParameterManager::class);
        $parameters->method('getValue')->with(TwoFactorReminder::NAMESPACE, TwoFactorReminder::KEY)->willReturn($setting);

        return new TwoFactorReminder($this->sensitiveRoles('ROLE_TRESORIER'), new TwoFactorStatus(), $parameters);
    }
}
