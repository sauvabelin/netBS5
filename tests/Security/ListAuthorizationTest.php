<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Any list can be asked for by its alias, on a route that only needs ROLE_USER:
 * each one must ask for the same role as the page that shows it.
 */
final class ListAuthorizationTest extends WebTestCase
{
    use UserFactoryTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function getAs(array $roles, string $url): void
    {
        $user = $this->persistUser($this->client, 'list-authz-' . strtolower(implode('-', $roles)), roles: $roles);
        $this->client->loginUser($user, 'netbs');
        $this->client->request('GET', $url);
    }

    public static function lists(): array
    {
        $list = '/netBS/ajax-list/html/';

        return [
            'initial passwords' => ['/netBS/bs/user/latest-accounts', 'ROLE_SG'],
            'every famille'     => ['/netBS/bs/merge-family/merger', 'ROLE_SG'],
            'audit log'         => [$list . 'netbs.core.audit_log', 'ROLE_SG'],
            'users'             => [$list . 'netbs.secure.users', 'ROLE_ADMIN'],
            'open factures'     => [$list . 'ovesco.facturation.factures_ouvertes', 'ROLE_TRESORIER'],
            'to print'          => [$list . 'ovesco.facturation.factures_attente_impression', 'ROLE_TRESORIER'],
            'to be paid'        => [$list . 'ovesco.facturation.factures_attente_paiement', 'ROLE_TRESORIER'],
            'open créances'     => [$list . 'ovesco.facturation.creances_ouvertes', 'ROLE_TRESORIER'],
            'debiteur créances' => [$list . 'ovesco.facturation.debiteur_creances?params={"debiteurId":"famille:0"}', 'ROLE_TRESORIER'],
        ];
    }

    /** @dataProvider lists */
    public function test_a_plain_user_is_refused(string $url): void
    {
        $this->getAs(['ROLE_USER'], $url);

        $this->assertResponseStatusCodeSame(403);
    }

    public function test_a_plain_user_cannot_pick_familles_to_merge(): void
    {
        $this->getAs(['ROLE_USER'], '/netBS/bs/merge-family/choose-what');

        $this->assertResponseStatusCodeSame(403);
    }

    /** @dataProvider lists */
    public function test_the_role_of_the_page_is_enough(string $url, string $role): void
    {
        $this->getAs(['ROLE_USER', $role], $url);

        $this->assertResponseIsSuccessful();
    }
}
