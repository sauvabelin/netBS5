<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\BSGroupe;
use App\Entity\BSMembre;
use App\Entity\BSUser;
use App\Entity\Intendant;
use App\Tests\Support\FichierRowsTrait;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\FichierBundle\Entity\Attribution;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Geniteur;
use NetBS\FichierBundle\Entity\Telephone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** A plain user must not reach the data of a family that is not theirs. */
final class StrangerDataAuthorizationTest extends WebTestCase
{
    use UserFactoryTrait, FichierRowsTrait;

    private const NOM   = 'StrangerDataTest';
    private const PHONE = '0791112233';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private BSUser $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();

        $this->user = $this->persistUser($this->client, 'stranger-plain', roles: ['ROLE_USER']);
        $this->client->loginUser($this->user, 'netbs');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->removeFichierRows($this->em);
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $db       = $this->em->getConnection();
        $familles = "SELECT id FROM netbs_fichier_familles WHERE nom LIKE '" . self::NOM . "%'";
        $membres  = "SELECT id FROM sauvabelin_netbs_membres WHERE famille_id IN ($familles)";
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $db->executeStatement("DELETE FROM netbs_core_dynamic_lists WHERE name LIKE 'stranger-%'");
        $db->executeStatement("UPDATE sauvabelin_netbs_groupes SET parent_id = NULL WHERE nom LIKE 'stranger %'");
        $db->executeStatement("DELETE FROM apmbs_intendant WHERE nom LIKE 'stranger-%'");
        $db->executeStatement("DELETE FROM netbs_core_audit_log WHERE user_id IN (SELECT id FROM sauvabelin_netbs_users WHERE username LIKE 'stranger-%')");
        $db->executeStatement("DELETE FROM sauvabelin_netbs_users WHERE username LIKE 'stranger-%'");
        $db->executeStatement("DELETE FROM netbs_fichier_attributions WHERE membre_id IN ($membres)");
        $contacts = $db->fetchFirstColumn("SELECT contactInformation_id FROM netbs_fichier_geniteurs WHERE famille_id IN ($familles) AND contactInformation_id IS NOT NULL
            UNION SELECT contactInformation_id FROM sauvabelin_netbs_membres WHERE famille_id IN ($familles) AND contactInformation_id IS NOT NULL");
        foreach ($contacts as $id) {
            $db->executeStatement("DELETE FROM netbs_fichier_telephones WHERE contactInformation_id = $id");
            $db->executeStatement("DELETE FROM netbs_fichier_contact_informations WHERE id = $id");
        }
        $db->executeStatement("DELETE FROM netbs_fichier_geniteurs WHERE famille_id IN ($familles)");
        $db->executeStatement("DELETE FROM sauvabelin_netbs_membres WHERE famille_id IN ($familles)");
        $db->executeStatement("DELETE FROM netbs_fichier_familles WHERE nom LIKE '" . self::NOM . "%'");
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** A child and a parent; the parent has a phone number. */
    private function famille(string $suffix, string $phone): BSMembre
    {
        $geniteur = new Geniteur();
        $geniteur->setPrenom('Parent');
        $geniteur->setSexe('femme');
        $geniteur->setStatut(Geniteur::MERE);
        $geniteur->setContactInformation(new ContactInformation());
        $geniteur->addTelephone(new Telephone($phone));

        $membre = new BSMembre();
        $membre->setPrenom('Enfant' . $suffix);
        $membre->setSexe('homme');
        $membre->setStatut(BSMembre::INSCRIT);
        $membre->setNaissance(new \DateTime('2012-03-04'));
        $membre->setInscription(new \DateTime('2020-01-01'));

        $famille = new Famille();
        $famille->setNom(self::NOM . $suffix);
        $famille->addGeniteur($geniteur);
        $famille->addMembre($membre);
        $this->em->persist($famille);
        $this->em->flush();

        return $membre;
    }

    private function stranger(): BSMembre
    {
        return $this->famille('Autre', self::PHONE);
    }

    private function loginAs(string ...$roles): void
    {
        $this->user = $this->persistUser($this->client, 'stranger-' . strtolower(implode('-', $roles)), roles: ['ROLE_USER', ...$roles]);
        $this->client->loginUser($this->user, 'netbs');
    }

    private function attribution(BSMembre $membre, BSGroupe $groupe): Attribution
    {
        $attribution = new Attribution();
        $attribution->setMembre($membre);
        $attribution->setGroupe($groupe);
        $attribution->setFonction($this->createFonction($this->em));
        $attribution->setDateDebut(new \DateTime('-1 year'));
        $this->em->persist($attribution);
        $this->em->flush();

        return $attribution;
    }

    // ---- Searches

    public function test_membre_search_needs_the_role_of_its_menu_link(): void
    {
        $this->client->request('GET', '/netBS/fichier/membre/search');
        $this->assertResponseStatusCodeSame(403);

        $this->loginAs('ROLE_READ_EVERYWHERE');
        $this->client->request('GET', '/netBS/fichier/membre/search');
        $this->assertResponseIsSuccessful();
    }

    public function test_famille_search_only_returns_readable_familles(): void
    {
        $this->stranger();

        $this->assertSame([], $this->searchFamilles());

        $this->loginAs('ROLE_READ_EVERYWHERE');
        $this->assertSame([self::NOM . 'Autre'], array_column($this->searchFamilles(), 'nom'));
    }

    private function searchFamilles(): array
    {
        $this->client->request('GET', '/netBS/bs/search', ['term' => self::NOM]);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    // ---- Adding a membre

    private const ADD_URL = '/netBS/bs/membre/nouveau';

    /** @dataProvider rolesBelowSg */
    public function test_only_the_sg_can_add_a_membre(string ...$roles): void
    {
        $this->loginAs(...$roles);
        $familleId = $this->stranger()->getFamille()->getId();

        $this->client->request('GET', self::ADD_URL);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::ADD_URL, ['circulaire_membre' => ['familleId' => $familleId]]);
        $this->assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/netBS/dynamic-list/manage/lists');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(self::ADD_URL, (string) $this->client->getResponse()->getContent());
    }

    public static function rolesBelowSg(): array
    {
        return ['plain user' => [], 'reads everything' => ['ROLE_READ_EVERYWHERE'], 'creates everywhere' => ['ROLE_READ_EVERYWHERE', 'ROLE_CREATE_EVERYWHERE']];
    }

    public function test_the_sg_can_add_a_membre_to_an_existing_famille(): void
    {
        $this->loginAs('ROLE_SG');
        $familleId = $this->stranger()->getFamille()->getId();
        $groupeId  = $this->createGroupe($this->em)->getId();
        $fonction  = $this->createFonction($this->em)->getId();

        $page = $this->client->request('GET', self::ADD_URL);
        $this->assertStringContainsString('href="' . self::ADD_URL . '"', (string) $this->client->getResponse()->getContent());
        $values = $page->filter('form[name=circulaire_membre]')->form()->getPhpValues();
        $values['circulaire_membre'] = array_replace($values['circulaire_membre'], [
            'familleId' => $familleId, 'prenom' => 'Nouveau', 'nom' => self::NOM, 'sexe' => 'homme',
            'naissance' => '01.01.2010', 'groupe' => $groupeId, 'fonction' => $fonction,
        ]);
        $this->client->request('POST', self::ADD_URL, $values);

        $this->assertResponseRedirects();
        $db = $this->em->getConnection();
        $this->assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM sauvabelin_netbs_membres WHERE famille_id = ?', [$familleId]));
        $this->assertSame('valide', $db->fetchOne('SELECT validity FROM netbs_fichier_familles WHERE id = ?', [$familleId]));
    }

    // ---- Personal lists

    private function ownList(): DynamicList
    {
        $list = (new DynamicList())->setName('stranger-list')->setItemsClass(BSMembre::class);
        $list->setOwner($this->user);
        $this->em->persist($list);
        $this->em->flush();

        return $list;
    }

    /** @return int[] ids in the list after the call */
    private function addToOwnList(object $item): array
    {
        $listId = $this->ownList()->getId();
        $this->em->clear(); // the items of a list are only filled in when it is loaded
        $this->client->request('POST', '/netBS/dynamic-list/items/direct-add', [
            'listId'      => $listId,
            'selectedIds' => [$item->getId()],
            'itemsClass'  => base64_encode($item::class),
        ]);
        $this->assertResponseIsSuccessful();

        return $this->listIds($listId);
    }

    private function listIds(int $listId): array
    {
        $this->em->clear();

        return $this->em->find(DynamicList::class, $listId)->_getItemIds();
    }

    public function test_a_stranger_cannot_be_put_on_a_list(): void
    {
        $this->assertSame([], $this->addToOwnList($this->stranger()));
    }

    /** Everyone may read an attribution, and a list of membres turns it into its membre. */
    public function test_a_stranger_cannot_be_put_on_a_list_through_their_attribution(): void
    {
        $this->assertSame([], $this->addToOwnList($this->attribution($this->stranger(), $this->createGroupe($this->em))));
    }

    public function test_a_readable_membre_can_be_put_on_a_list(): void
    {
        $this->loginAs('ROLE_READ_EVERYWHERE');
        $membre = $this->stranger();

        $this->assertSame([$membre->getId()], $this->addToOwnList($membre));
    }

    // ---- Inline edit

    private function edit(object $item, string $field, string $type, mixed $value, ?string $class = null, bool $multiple = false): void
    {
        $this->client->request('POST', '/netBS/utils/xeditable', [
            'pk'    => (string) $item->getId(),
            'name'  => json_encode([
                'field'     => $field,
                'type'      => $type,
                'itemClass' => base64_encode($item::class),
                'class'     => base64_encode((string) $class),
                'multiple'  => $multiple ? 'true' : 'false',
            ]),
            'value' => $value,
        ]);
    }

    public function test_a_list_can_be_renamed_but_not_filled_inline(): void
    {
        $list = $this->ownList();

        $this->edit($list, 'items', 'ajax_select2_document', [$this->stranger()->getId()], BSMembre::class, true);
        $this->assertResponseStatusCodeSame(403);
        $this->edit($list, 'itemsClass', 'text', Attribution::class);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([], $this->listIds($list->getId()));

        $this->edit($list, 'name', 'text', 'stranger-renamed');
        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $this->assertSame('stranger-renamed', $this->em->find(DynamicList::class, $list->getId())->getName());
    }

    /** @dataProvider documentTypes */
    public function test_a_parent_cannot_take_over_the_contact_record_of_a_stranger(string $type): void
    {
        $own      = $this->famille('Propre', '0790000000');
        $contact  = $this->stranger()->getFamille()->getGeniteurs()->first()->getContactInformation();
        $geniteur = $own->getFamille()->getGeniteurs()->first();
        $before   = $this->contactId($geniteur);
        $contactId = (string) $this->em->getUnitOfWork()->getSingleIdentifierValue($contact);
        $this->user->setMembre($own);
        $this->em->flush();

        $this->edit($geniteur, 'contactInformation', $type, $contactId, ContactInformation::class);

        $this->assertResponseStatusCodeSame(403);
        $this->em->clear();
        $this->assertSame($before, $this->contactId($geniteur));

        $this->client->request('GET', '/netBS/fichier/famille/page/' . $own->getFamille()->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(self::PHONE, (string) $this->client->getResponse()->getContent());
    }

    private function contactId(Geniteur $geniteur): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT contactInformation_id FROM netbs_fichier_geniteurs WHERE id = ?', [$geniteur->getId()]);
    }

    public static function documentTypes(): array
    {
        return [['ajax_select2_document'], ['select2_document']];
    }

    public function test_the_sg_can_still_move_an_attribution_to_another_groupe(): void
    {
        $this->loginAs('ROLE_SG');
        $attribution = $this->attribution($this->stranger(), $this->createGroupe($this->em));
        $target      = $this->createGroupe($this->em);

        $this->edit($attribution, 'groupe', 'ajax_select2_document', (string) $target->getId(), BSGroupe::class);

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $this->assertSame($target->getId(), $this->em->find(Attribution::class, $attribution->getId())->getGroupe()->getId());
    }

    /** Accounts are not readable by others, but Select2 offers every username: the choice must still save. */
    public function test_a_cabin_manager_can_still_link_an_account_to_an_intendant(): void
    {
        $this->loginAs('ROLE_APMBS');
        $account   = $this->persistUser($this->client, 'stranger-account', roles: ['ROLE_USER']);
        $intendant = new Intendant();
        $intendant->setNom('stranger-intendant');
        $intendant->setEmail('stranger@example.test');
        $intendant->setPhone('0790000000');
        $this->em->persist($intendant);
        $this->em->flush();

        $this->edit($intendant, 'user', 'ajax_select2_document', (string) $account->getId(), BSUser::class);

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $this->assertSame($account->getId(), $this->em->find(Intendant::class, $intendant->getId())->getUser()->getId());
    }

    // ---- Group statistics

    /** The oldest groupe is the deepest one: ids go down as the tree goes down. */
    private function groupeWithAMembreTwoLevelsDown(): BSGroupe
    {
        $sub  = $this->createGroupe($this->em, 'stranger sub');
        $mid  = $this->createGroupe($this->em, 'stranger mid');
        $root = $this->createGroupe($this->em, 'stranger root');
        $root->addEnfant($mid);
        $mid->addEnfant($sub);
        $this->attribution($this->stranger(), $sub);

        return $root;
    }

    private function requestStats(BSGroupe $groupe, int $steps): void
    {
        $this->client->request('GET', '/netBS/fichier/groupe/statistics/effectifs/' . $groupe->getId(), [
            'begin' => (new \DateTime('-1 month'))->format('d.m.Y'),
            'end'   => (new \DateTime())->format('d.m.Y'),
            'steps' => $steps,
        ]);
    }

    public function test_statistics_are_refused_to_someone_who_cannot_read_the_groupe(): void
    {
        $this->requestStats($this->groupeWithAMembreTwoLevelsDown(), 5);

        $this->assertResponseStatusCodeSame(403);
    }

    public function test_statistics_count_every_level_and_cap_the_number_of_points(): void
    {
        $this->loginAs('ROLE_READ_EVERYWHERE');
        $groupe = $this->groupeWithAMembreTwoLevelsDown();

        $this->requestStats($groupe, 5);
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $stats = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame([1, 1, 1, 1, 1], array_column($stats, 'countAll'));
        $this->assertSame([1, 1, 1, 1, 1], array_column($stats, 'countHomme'));

        $this->requestStats($groupe, 100000);
        $this->assertCount(200, json_decode((string) $this->client->getResponse()->getContent(), true));
    }
}
