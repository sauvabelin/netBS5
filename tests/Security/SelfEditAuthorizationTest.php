<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\BSUser;
use App\Tests\Support\UserFactoryTrait;
use NetBS\SecureBundle\Entity\Role;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A user may edit their own account (UserVoter), but through the generic
 * XEditable endpoint the client picks the field: only the email is theirs to change.
 */
final class SelfEditAuthorizationTest extends WebTestCase
{
    use UserFactoryTrait;

    private KernelBrowser $client;
    private BSUser $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->user   = $this->persistUser($this->client, 'self-edit-user', email: 'self-edit@example.test', roles: ['ROLE_USER']);
        $this->client->loginUser($this->user, 'netbs');
    }

    private function editSelf(array $name, mixed $value): void
    {
        $this->client->request('POST', '/netBS/utils/xeditable', [
            'pk'    => (string) $this->user->getId(),
            'name'  => json_encode($name + ['multiple' => false, 'itemClass' => base64_encode(BSUser::class)]),
            'value' => $value,
        ]);
    }

    public function test_user_cannot_grant_themselves_a_role(): void
    {
        $admin = $this->client->getContainer()->get('doctrine.orm.entity_manager')
            ->getRepository(Role::class)->findOneBy(['role' => 'ROLE_ADMIN']);

        $this->editSelf(['field' => 'roles', 'type' => 'select2_document', 'class' => base64_encode(Role::class), 'multiple' => 'true'], [(string) $admin->getId()]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertNotContains('ROLE_ADMIN', $this->reloadUser($this->client, 'self-edit-user')->getRolesAsString());
    }

    public function test_user_cannot_toggle_their_own_flags(): void
    {
        $this->editSelf(['field' => 'nextcloudAdmin', 'type' => 'switch'], ['1']);

        $this->assertResponseStatusCodeSame(403);
        $this->assertFalse($this->reloadUser($this->client, 'self-edit-user')->isNextcloudAdmin());
    }

    /** ROLE_SG inherits ROLE_UPDATE_EVERYWHERE; that must not reach other accounts (email → reset → takeover). */
    public function test_sg_cannot_change_another_users_email(): void
    {
        $sg = $this->persistUser($this->client, 'self-edit-sg', roles: ['ROLE_SG']);
        $this->client->loginUser($sg, 'netbs');

        $this->editSelf(['field' => 'email', 'type' => 'email'], 'attacker@example.test');

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame('self-edit@example.test', $this->reloadUser($this->client, 'self-edit-user')->getEmail());
    }

    /** PropertyAccessor finds setEmail() for all of these; an address only changes through a verified link. */
    public function test_an_admin_cannot_change_an_email_inline_under_any_spelling(): void
    {
        $this->client->loginUser($this->persistUser($this->client, 'self-edit-admin', roles: ['ROLE_USER', 'ROLE_ADMIN']), 'netbs');

        foreach (['email', 'Email', '_email', 'email_'] as $field) {
            $this->editSelf(['field' => $field, 'type' => 'text'], 'attacker@example.test');

            $this->assertSame('self-edit@example.test', $this->storedValue('email'), $field);
            $this->assertResponseStatusCodeSame(403, $field);
        }
    }

    public function test_an_admin_can_still_switch_an_access_inline(): void
    {
        $this->client->loginUser($this->persistUser($this->client, 'self-edit-admin', roles: ['ROLE_USER', 'ROLE_ADMIN']), 'netbs');
        $this->assertSame(1, (int) $this->storedValue('wiki_account'));

        $this->editSelf(['field' => 'wikiAccount', 'type' => 'switch'], ['']);

        $this->assertResponseIsSuccessful();
        $this->assertSame(0, (int) $this->storedValue('wiki_account'));
    }

    private function storedValue(string $column): mixed
    {
        return $this->client->getContainer()->get('doctrine.orm.entity_manager')->getConnection()
            ->fetchOne("SELECT $column FROM sauvabelin_netbs_users WHERE username = 'self-edit-user'");
    }
}
