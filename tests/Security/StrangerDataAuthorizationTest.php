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
use Iacopo\MailingBundle\Entity\MailingList;
use Iacopo\MailingBundle\Entity\MailingTarget;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\FichierBundle\Entity\Attribution;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Distinction;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Geniteur;
use NetBS\FichierBundle\Entity\Telephone;
use NetBS\SecureBundle\Entity\Role;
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

        $this->loginAs();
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
        $db->executeStatement("DELETE FROM netbs_fichier_obtentions_distinction WHERE membre_id IN ($membres)");
        $db->executeStatement("DELETE FROM netbs_fichier_distinctions WHERE nom LIKE 'stranger-%'");
        $db->executeStatement("DELETE FROM netbs_fichier_fonctions WHERE nom LIKE 'stranger-%'");
        $db->executeStatement("DELETE c, t FROM netbs_fichier_contact_informations c
            LEFT JOIN netbs_fichier_telephones t ON t.contactInformation_id = c.id
            WHERE c.id IN (SELECT contactInformation_id FROM netbs_fichier_geniteurs WHERE famille_id IN ($familles)
                UNION SELECT contactInformation_id FROM sauvabelin_netbs_membres WHERE famille_id IN ($familles))");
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
    public function test_a_parent_cannot_take_over_the_contact_record_of_a_stranger(string $type, int $status): void
    {
        $own      = $this->famille('Propre', '0790000000');
        $geniteur = $own->getFamille()->getGeniteurs()->first();
        $before   = $this->contactId($geniteur);
        $contactId = (string) $this->contactId($this->stranger()->getFamille()->getGeniteurs()->first());
        $this->user->setMembre($own);
        $this->em->flush();

        $this->edit($geniteur, 'contactInformation', $type, $contactId, ContactInformation::class);

        $this->assertResponseStatusCodeSame($status);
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
        return ['record refused' => ['ajax_select2_document', 400], 'type refused' => ['select2_document', 403]];
    }

    private function column(string $table, string $column, object $row): mixed
    {
        return $this->em->getConnection()->fetchOne("SELECT $column FROM $table WHERE id = ?", [$row->getId()]);
    }

    /** Everyone may read an attribution, and it carries the roles of its fonction. */
    public function test_a_link_held_by_the_other_record_cannot_be_edited(): void
    {
        $own         = $this->famille('Propre', '0790000000');
        $attribution = $this->attribution($this->stranger(), $this->createGroupe($this->em));
        $before      = $this->column('netbs_fichier_attributions', 'membre_id', $attribution);
        $this->user->setMembre($own);
        $this->em->flush();

        foreach (['attributions', '_attributions'] as $field) { // PropertyAccessor finds the same setter for both
            $this->edit($own, $field, 'ajax_select2_document', [(string) $attribution->getId()], Attribution::class, true);
            $this->assertResponseStatusCodeSame(403);
            $this->assertSame($before, $this->column('netbs_fichier_attributions', 'membre_id', $attribution));
        }
    }

    /** Once moved, a membre is family: a check that runs after the move would let them read everything. */
    public function test_a_membre_cannot_move_into_a_strangers_famille(): void
    {
        $own      = $this->famille('Propre', '0790000000');
        $before   = $this->column('sauvabelin_netbs_membres', 'famille_id', $own);
        $stranger = $this->stranger()->getFamille();
        $this->user->setMembre($own);
        $this->em->flush();

        $this->edit($own, 'famille', 'ajax_select2_document', (string) $stranger->getId(), Famille::class);

        $this->assertSame($before, $this->column('sauvabelin_netbs_membres', 'famille_id', $own));
        $this->assertResponseStatusCodeSame(400);
    }

    /** These types find or edit records on their own, past the check on the linked ones. */
    public function test_only_the_types_of_the_inline_editor_are_accepted(): void
    {
        $own      = $this->famille('Propre', '0790000000');
        $geniteur = $own->getFamille()->getGeniteurs()->first();
        $before   = $this->column('netbs_fichier_geniteurs', 'famille_id', $geniteur);
        $stranger = $this->stranger()->getFamille();
        $this->user->setMembre($own);
        $this->em->flush();

        $this->edit($geniteur, 'famille', 'debiteur', 'famille:' . $stranger->getId());
        $this->assertResponseStatusCodeSame(403);
        $this->edit($geniteur, 'famille', 'famille', ['nom' => 'stranger renamed']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame($before, $this->column('netbs_fichier_geniteurs', 'famille_id', $geniteur));
        $this->assertSame(self::NOM . 'Propre', $this->column('netbs_fichier_familles', 'nom', $own->getFamille()));
    }

    /** @dataProvider inlineFields */
    public function test_a_parent_can_still_edit_their_own_record(string $field, string $type, string $value): void
    {
        $own      = $this->famille('Propre', '0790000000');
        $geniteur = $own->getFamille()->getGeniteurs()->first();
        $this->user->setMembre($own);
        $this->em->flush();

        $this->edit($geniteur, $field, $type, $value);

        $this->assertResponseIsSuccessful();
        $this->assertSame($value, $this->column('netbs_fichier_geniteurs', $field, $geniteur));
    }

    public static function inlineFields(): array
    {
        return [
            'text'     => ['profession', 'text', 'Boulangère'],
            'textarea' => ['remarques', 'textarea', "Deux\nlignes"],
            'choice'   => ['statut', 'choice', Geniteur::AUTRE],
        ];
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

    // ---- Attributions

    private function attributionUrl(BSMembre $membre): string
    {
        return '/netBS/fichier/attribution/modal/creation/' . $membre->getId();
    }

    /** An attribution gives its fonction's roles, and everyone may update their own membre. */
    public function test_a_membre_cannot_give_themselves_an_attribution(): void
    {
        $own = $this->famille('Propre', '0790000000');
        $this->user->setMembre($own);
        $this->em->flush();

        $this->client->request('GET', $this->attributionUrl($own));
        $this->assertResponseStatusCodeSame(403);
        $this->submitAttribution($own, []);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, $this->countAttributions($own));
    }

    /** The form shows the full name of the membre in its URL. */
    public function test_the_attribution_form_does_not_name_a_stranger(): void
    {
        $this->client->request('GET', $this->attributionUrl($this->stranger()));

        $this->assertResponseStatusCodeSame(403);
    }

    public function test_the_sg_can_still_add_an_attribution(): void
    {
        $this->loginAs('ROLE_SG');
        $membre = $this->stranger();
        $page   = $this->client->request('GET', $this->attributionUrl($membre));
        $this->assertResponseIsSuccessful();

        $this->submitAttribution($membre, $page->filter('form')->form()->getPhpValues()['attribution']);

        $this->assertSame(1, $this->countAttributions($membre));
    }

    private function submitAttribution(BSMembre $membre, array $shown): void
    {
        $this->client->request('POST', $this->attributionUrl($membre), ['attribution' => array_replace($shown, [
            'membre'    => $membre->getId(),
            'fonction'  => $this->createFonction($this->em)->getId(),
            'groupe'    => $this->createGroupe($this->em)->getId(),
            'dateDebut' => '01.01.2020',
        ])]);
    }

    private function countAttributions(BSMembre $membre): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM netbs_fichier_attributions WHERE membre_id = ?', [$membre->getId()]);
    }

    // ---- Distinctions

    /** @dataProvider distinctionGivers */
    public function test_only_the_sg_can_give_a_distinction(string $role, bool $given): void
    {
        $this->loginAs($role);
        $own = $this->famille('Propre', '0790000000');
        $this->user->setMembre($own);
        $distinction = new Distinction('stranger-distinction');
        $this->em->persist($distinction);
        $this->em->flush();

        $this->submitForm('/netBS/fichier/obtention-distinction/modal/creation/' . $own->getId(), 'obtention_distinction', [
            'membre' => $own->getId(), 'distinction' => $distinction->getId(), 'date' => '01.01.2020',
        ]);

        if (!$given)
            $this->assertResponseStatusCodeSame(403);
        $this->assertSame($given ? 1 : 0, (int) $this->em->getConnection()
            ->fetchOne('SELECT COUNT(*) FROM netbs_fichier_obtentions_distinction WHERE membre_id = ?', [$own->getId()]));
    }

    public static function distinctionGivers(): array
    {
        return ['plain user' => ['ROLE_USER', false], 'SG' => ['ROLE_SG', true]];
    }

    /** Opens the form, then sends it with $values over what it shows. */
    private function submitForm(string $url, string $name, array $values): void
    {
        $form  = $this->client->request('GET', $url)->filter("form[name=$name]");
        $shown = $form->count() ? $form->form()->getPhpValues()[$name] : [];
        $this->client->request('POST', $url, [$name => array_replace($shown, $values)]);
    }

    // ---- Records picked in a form

    /** @dataProvider targetFamilles */
    public function test_a_parent_only_adds_a_parent_to_their_own_famille(bool $stranger): void
    {
        $own    = $this->famille('Propre', '0790000000');
        $target = $stranger ? $this->stranger() : $own;
        $this->user->setMembre($own);
        $this->em->flush();

        $this->submitForm('/netBS/fichier/geniteur/create-for-famille/' . $own->getFamille()->getId(), 'geniteur', [
            'prenom' => 'Nouveau', 'sexe' => 'homme', 'statut' => Geniteur::PERE,
            'adresses' => [], 'telephones' => [], 'emails' => [], // the page drops their blank template rows
        ] + ($stranger ? ['famille' => $target->getFamille()->getId()] : []));

        $added = $this->em->getConnection()->fetchFirstColumn("SELECT famille_id FROM netbs_fichier_geniteurs WHERE prenom = 'Nouveau'");
        $this->assertSame($stranger ? [] : [$own->getFamille()->getId()], $added);
        $this->assertStringNotContainsString(self::NOM . 'Autre', (string) $this->client->getResponse()->getContent());
    }

    public static function targetFamilles(): array
    {
        return ['their own' => [false], 'a stranger\'s' => [true]];
    }

    /** A fonction gives its roles, and only an admin may see or hand those out. */
    public function test_the_sg_cannot_put_a_role_on_a_new_fonction(): void
    {
        $this->loginAs('ROLE_SG');
        $admin  = $this->em->getRepository(Role::class)->findOneBy(['role' => 'ROLE_ADMIN'])->getId();
        $values = ['nom' => 'stranger-fonction', 'abbreviation' => 'STR', 'poids' => 1];
        $count  = fn() => (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM netbs_fichier_fonctions WHERE nom = 'stranger-fonction'");

        $this->submitForm('/netBS/fichier/fonction/modal/add', 'fonction', $values + ['roles' => [$admin]]);
        $this->assertSame(0, $count());
        $this->assertStringNotContainsString('ROLE_ADMIN', (string) $this->client->getResponse()->getContent());

        $this->submitForm('/netBS/fichier/fonction/modal/add', 'fonction', $values);
        $this->assertSame(1, $count());
    }

    /** Someone else may have picked a record the user cannot read: saving the form again must keep it. */
    public function test_a_form_keeps_an_unreadable_record_but_refuses_a_new_one(): void
    {
        $this->loginAs('ROLE_MAILING');
        $kept   = $this->createGroupe($this->em, 'stranger kept');
        $other  = $this->createGroupe($this->em, 'stranger other');
        $list   = (new MailingList())->setName('stranger-list')->setBaseAddress('stranger-list@example.test');
        $target = (new MailingTarget())->setType(MailingTarget::TYPE_UNITE)->setTargetGroup($kept);
        $list->addTarget($target);
        $this->em->persist($list);
        $this->em->flush();
        $url = '/netBS/mailing/target/' . $target->getId() . '/edit';

        try {
            $this->submitForm($url, 'mailing_target', []);
            $this->assertResponseRedirects();
            $this->assertSame($kept->getId(), $this->column('mailing_target', 'targetGroup_id', $target));

            $this->submitForm($url, 'mailing_target', ['targetGroup' => $other->getId()]);
            $this->assertResponseStatusCodeSame(422);
            $this->assertSame($kept->getId(), $this->column('mailing_target', 'targetGroup_id', $target));
        } finally {
            $this->em->getConnection()->executeStatement('DELETE FROM mailing_target WHERE id = ?', [$target->getId()]);
            $this->em->getConnection()->executeStatement('DELETE FROM mailing_list WHERE id = ?', [$list->getId()]);
        }
    }

    // ---- Groupe tree

    public function test_a_groupe_cannot_be_moved_under_itself_or_its_descendants(): void
    {
        $this->loginAs('ROLE_SG');
        $root = $this->groupeWithAMembreTwoLevelsDown();
        $mid  = $root->getEnfants()->first();
        $sub  = $mid->getEnfants()->first();

        foreach ([$root, $mid, $sub] as $parent) {
            $this->edit($root, 'parent', 'ajax_select2_document', (string) $parent->getId(), BSGroupe::class);
            $this->assertResponseStatusCodeSame(400);
            $this->assertStringContainsString('sous-groupes', json_decode((string) $this->client->getResponse()->getContent())->message);
            $this->assertNull($this->column('sauvabelin_netbs_groupes', 'parent_id', $root));
        }

        $other = $this->createGroupe($this->em, 'stranger other');
        $this->edit($sub, 'parent', 'ajax_select2_document', (string) $other->getId(), BSGroupe::class);
        $this->assertResponseIsSuccessful();
        $this->assertSame($other->getId(), (int) $this->column('sauvabelin_netbs_groupes', 'parent_id', $sub));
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

    /** A loop saved before they were refused must not hang the page. */
    public function test_statistics_survive_a_groupe_placed_under_its_own_descendant(): void
    {
        $this->loginAs('ROLE_READ_EVERYWHERE');
        $root = $this->groupeWithAMembreTwoLevelsDown();
        $sub  = $root->getEnfants()->first()->getEnfants()->first();
        $this->em->getConnection()->executeStatement('UPDATE sauvabelin_netbs_groupes SET parent_id = ? WHERE id = ?', [$sub->getId(), $root->getId()]);
        $this->em->clear();

        $this->requestStats($root, 1);

        $this->assertResponseIsSuccessful();
        $this->assertSame([1], array_column(json_decode((string) $this->client->getResponse()->getContent(), true), 'countAll'));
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
