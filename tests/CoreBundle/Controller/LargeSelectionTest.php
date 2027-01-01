<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\Controller;

use App\Entity\BSMembre;
use App\Entity\BSUser;
use App\Tests\Support\PersistedMembreTrait;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\FichierBundle\Entity\Email;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** Every action on a selection reads it from one field, and the bulk edit reads its packed form (LargePost). */
final class LargeSelectionTest extends WebTestCase
{
    use PersistedMembreTrait;
    use UserFactoryTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private BSUser $user;
    /** @var list<int> */
    private array $membres;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // keeps the transaction open between requests
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $membres = array_map(fn (string $nom) => $this->persistMembre($this->em, $nom), ['Selection-A', 'Selection-B', 'Selection-C']);
        $membres[0]->getFamille()->addEmail(new Email('selection@example.test'));
        $this->user = $this->persistUser($this->client, 'large-selection', roles: ['ROLE_USER', 'ROLE_TRESORIER', 'ROLE_READ_EVERYWHERE', 'ROLE_UPDATE_EVERYWHERE']);
        $this->em->flush();
        $this->membres = array_map(fn (BSMembre $membre) => $membre->getId(), $membres);
        $this->client->loginUser($this->user, 'netbs');
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    /** @param list<int> $ids */
    private function openPopUp(string $url, string $field, array $ids, array $parameters = []): Crawler
    {
        $page = $this->client->request('POST', $url, [$field => json_encode($ids)] + $parameters);
        $this->assertResponseIsSuccessful();

        return $page;
    }

    /** @return iterable<string, array{string, string}> */
    public static function popUps(): iterable
    {
        yield 'créances' => ['/netBS/facturation/creances/modal-add', 'mass_creance[selectedIds]'];
        yield 'rappels' => ['/netBS/facturation/rappel/modal-add', 'mass_rappel[selectedIds]'];
        yield 'modèle de facture' => ['/netBS/facturation/factures/modal-assign-model', 'mass_assign_model[selectedIds]'];
    }

    /** @dataProvider popUps */
    public function test_the_pop_up_keeps_the_whole_selection(string $url, string $field): void
    {
        $ids = range(1, 1500);

        $page = $this->openPopUp($url, 'selectedIds', $ids, ['itemsClass' => base64_encode(BSMembre::class)]);

        $this->assertSame($ids, json_decode($page->filter("[name='$field']")->attr('value'), true));
    }

    public function test_creances_are_added_then_merged(): void
    {
        $form = $this->openPopUp('/netBS/facturation/creances/modal-add', 'selectedIds', $this->membres, ['itemsClass' => base64_encode(BSMembre::class)])->filter('form')->form();
        $form['mass_creance[titre]'] = 'Large selection';
        $form['mass_creance[montant]'] = '10';
        $this->client->submit($form);
        $this->assertResponseStatusCodeSame(201);
        $creances = $this->em->getConnection()->fetchFirstColumn("SELECT id FROM ovesco_facturation_creances WHERE titre = 'Large selection'");
        $this->assertCount(3, $creances);

        $page = $this->openPopUp('/netBS/facturation/creances/merge', 'creanceIds', $creances);

        $this->assertSame($creances, json_decode($page->filter("[name$='[creanceIds]']")->attr('value'), true));
    }

    public function test_they_are_added_to_a_list(): void
    {
        $list = (new DynamicList())->setName('Large selection')->setItemsClass(BSMembre::class)->setOwner($this->user);
        $this->em->persist($list);
        $this->em->flush();

        $this->client->request('POST', '/netBS/dynamic-list/items/direct-add', ['listId' => $list->getId(), 'itemsClass' => base64_encode(BSMembre::class), 'selectedIds' => json_encode($this->membres)]);

        $this->assertSame(3, json_decode($this->client->getResponse()->getContent(), true)['count']);
    }

    public function test_their_emails_are_collected(): void
    {
        $this->openPopUp('/netBS/bs/netBS/mailing-list/emails', 'selectedIds', $this->membres, ['type' => 'parents', 'itemsClass' => base64_encode(BSMembre::class)]);

        $this->assertStringContainsString('selection@example.test', $this->client->getResponse()->getContent());
    }

    /** What the browser sends from the bulk edit page, after assets/lib/pack_form.js. */
    private function submitBulkEdit(string $naissance, ?string $token = null): void
    {
        $page = $this->client->request('POST', '/netBS/mass-updater/update-data', ['data' => json_encode(['updatedClass' => base64_encode(BSMembre::class), 'updatedIds' => $this->membres])]);
        $form = $page->filter('form[name=form]');
        $this->assertSame('formdata->mass-updater#pack', $form->attr('data-action'));

        $fields = [];
        foreach ($form->form()->getValues() as $name => $value) {
            $fields[] = [$name, match (true) {
                str_ends_with($name, '[naissance]') => $naissance,
                $name === 'form[_token]' => $token ?? $value,
                default => $value,
            }];
        }
        $this->client->request('POST', '/netBS/mass-updater/update-data', ['_packed' => json_encode($fields)]);
    }

    /** @return list<string> */
    private function naissances(): array
    {
        return $this->em->getConnection()->fetchFirstColumn('SELECT DISTINCT DATE(naissance) FROM sauvabelin_netbs_membres WHERE id IN (' . implode(',', $this->membres) . ')');
    }

    public function test_a_packed_bulk_edit_is_saved(): void
    {
        $this->submitBulkEdit('05.06.2013');

        $this->assertResponseRedirects();
        $this->assertSame(['2013-06-05'], $this->naissances());
    }

    public function test_a_refused_bulk_edit_says_why(): void
    {
        $this->submitBulkEdit('05.06.2013', token: 'expired');

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('CSRF', $this->client->getCrawler()->filter('form[name=form]')->text());
        $this->assertSame(['2012-03-04'], $this->naissances());
    }
}
