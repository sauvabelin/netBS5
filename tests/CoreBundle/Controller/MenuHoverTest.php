<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\Controller;

use App\Tests\Support\UserFactoryTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Turbo loads the links of the main menu on hover, and no others. */
final class MenuHoverTest extends WebTestCase
{
    use UserFactoryTrait;

    public function test_hovering_the_menu_changes_nothing(): void
    {
        $client = static::createClient();
        $client->disableReboot(); // one database connection, whose statements are counted
        $user = $this->persistUser($client, 'menu-hover', roles: ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_TRESORIER', 'ROLE_APMBS']);
        $client->loginUser($user, 'netbs');

        $crawler = $client->request('GET', '/netBS/secure/user/my-account');
        $this->assertSame('false', $crawler->filter('body')->attr('data-turbo-prefetch'));
        $menu = $crawler->filter('#_menu');
        $this->assertSame('true', $menu->attr('data-turbo-prefetch'));

        $links = array_unique($menu->filter('a[href]')->each(fn ($link) => $link->attr('href')));
        $this->assertGreaterThan(20, count($links));

        $connection = $client->getContainer()->get('doctrine')->getConnection();
        $writes = fn () => array_sum($connection->fetchFirstColumn(
            "SELECT VARIABLE_VALUE FROM information_schema.SESSION_STATUS WHERE VARIABLE_NAME IN ('COM_INSERT', 'COM_UPDATE', 'COM_DELETE', 'COM_REPLACE')"
        ));
        foreach ($links as $link) {
            $before = $writes();
            $client->request('GET', $link, server: ['HTTP_X_SEC_PURPOSE' => 'prefetch']);
            $this->assertSame($before, $writes(), "Opening $link changes the database");
        }
    }
}
