<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\BSMembre;
use App\Tests\Support\FichierRowsTrait;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\FichierBundle\Entity\Attribution;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Fonction;
use NetBS\SecureBundle\Entity\Role;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An attribution gives the roles of its fonction. The SG may appoint anyone; below them,
 * nobody gives a right they do not have, least of all to themselves.
 */
final class AppointmentAuthorizationTest extends WebTestCase
{
    use UserFactoryTrait, FichierRowsTrait;

    private const NOM        = 'AppointmentTest';
    private const BULK_ADDER = ['ROLE_USER', 'ROLE_READ_EVERYWHERE', 'ROLE_CREATE_EVERYWHERE'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private BSMembre $membre;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->removeFichierRows($this->em);
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $db      = $this->em->getConnection();
        $membres = "SELECT m.id FROM sauvabelin_netbs_membres m JOIN netbs_fichier_familles f ON f.id = m.famille_id WHERE f.nom = '" . self::NOM . "'";
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        $db->executeStatement("DELETE FROM netbs_core_audit_log WHERE user_id IN (SELECT id FROM sauvabelin_netbs_users WHERE username = 'appointment')");
        $db->executeStatement("DELETE FROM sauvabelin_netbs_users WHERE username = 'appointment'");
        $db->executeStatement("DELETE FROM netbs_fichier_attributions WHERE membre_id IN ($membres)");
        $db->executeStatement("DELETE r FROM fonction_role r JOIN netbs_fichier_fonctions f ON f.id = r.fonction_id WHERE f.nom = 'settings-test fonction'");
        $db->executeStatement("DELETE m FROM sauvabelin_netbs_membres m JOIN netbs_fichier_familles f ON f.id = m.famille_id WHERE f.nom = '" . self::NOM . "'");
        $db->executeStatement("DELETE FROM netbs_fichier_familles WHERE nom = '" . self::NOM . "'");
        $db->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Logs in someone with these roles, linked to a membre of their own. */
    private function loginAs(array $roles): void
    {
        $this->membre = new BSMembre();
        $this->membre->setPrenom('Self');
        $this->membre->setSexe('femme');
        $this->membre->setStatut(BSMembre::INSCRIT);
        $this->membre->setNaissance(new \DateTime('2000-01-01'));
        $this->membre->setInscription(new \DateTime('2020-01-01'));
        $famille = new Famille();
        $famille->setNom(self::NOM);
        $famille->addMembre($this->membre);
        $this->em->persist($famille);

        $user = $this->persistUser($this->client, 'appointment', roles: $roles);
        $user->setMembre($this->membre);
        $this->em->flush();
        $this->client->loginUser($user, 'netbs');
    }

    private function fonctionWith(?string $role): Fonction
    {
        $fonction = $this->createFonction($this->em);
        if ($role !== null) {
            $fonction->addRole($this->em->getRepository(Role::class)->findOneBy(['role' => $role]));
            $this->em->flush();
        }

        return $fonction;
    }

    /** @return int[] the fonctions the membre has now */
    private function fonctions(): array
    {
        return $this->em->getConnection()->fetchFirstColumn('SELECT fonction_id FROM netbs_fichier_attributions WHERE membre_id = ?', [$this->membre->getId()]);
    }

    /** @dataProvider appointments */
    public function test_bulk_add_gives_no_right_the_giver_lacks(array $giver, ?string $role, bool $allowed): void
    {
        $this->loginAs([...self::BULK_ADDER, ...$giver]);
        $fonction = $this->fonctionWith($role);
        $groupe   = $this->createGroupe($this->em);
        $url      = '/netBS/fichier/mass/adder';

        $page = $this->client->request('POST', $url, ['data' => json_encode([
            'updatedClass' => 'attribution', 'ownerClass' => base64_encode(BSMembre::class), 'ownerIds' => [$this->membre->getId()],
        ])]);
        $this->assertResponseIsSuccessful();
        $values = $page->filter('form[name=form]')->form()->getPhpValues();
        $values['form']['items'][0] = [
            'membre' => $this->membre->getId(), 'fonction' => $fonction->getId(), 'groupe' => $groupe->getId(), 'dateDebut' => '01.01.2020',
        ];
        $this->client->request('POST', $url, $values);

        $this->assertSame($allowed ? [$fonction->getId()] : [], $this->fonctions());
        $allowed ? $this->assertResponseRedirects() : $this->assertResponseStatusCodeSame(422);
        if (!$allowed)
            $this->assertStringContainsString('donne des droits que vous', (string) $this->client->getResponse()->getContent());
    }

    public static function appointments(): array
    {
        return [
            'no role'                          => [[], null, true],
            'a title without rights'           => [[], 'ROLE_CHEF_MEUTE', true],
            'a sensitive role'                 => [[], 'ROLE_TRESORIER', false],
            'a role that implies one'          => [[], 'ROLE_QM', false],
            'a sensitive role they hold'       => [['ROLE_TRESORIER'], 'ROLE_TRESORIER', true],
            'more than they hold'              => [['ROLE_TRESORIER'], 'ROLE_QM', false],
            'a right over the groupe'          => [[], 'ROLE_UPDATE', false],
            'a right they have everywhere'     => [['ROLE_UPDATE_EVERYWHERE'], 'ROLE_UPDATE', true],
            'the SG gives anything'            => [['ROLE_SG'], 'ROLE_COMMANDANT', true],
            'the SG gives even ROLE_ADMIN'     => [['ROLE_SG'], 'ROLE_ADMIN', true],
        ];
    }

    /** Below the SG an attribution is never changed, so a harmless one cannot be turned into another. */
    public function test_below_the_sg_an_attribution_cannot_be_changed(): void
    {
        $this->loginAs([...self::BULK_ADDER, 'ROLE_UPDATE_EVERYWHERE']);
        $plain       = $this->fonctionWith(null);
        $tresorier   = $this->fonctionWith('ROLE_TRESORIER');
        $attribution = (new Attribution())->setMembre($this->membre)->setFonction($plain)->setGroupe($this->createGroupe($this->em));
        $attribution->setDateDebut(new \DateTime('-1 year'));
        $this->em->persist($attribution);
        $this->em->flush();

        $this->client->request('POST', '/netBS/utils/xeditable', [
            'pk'    => (string) $attribution->getId(),
            'name'  => json_encode(['field' => 'fonction', 'type' => 'ajax_select2_document', 'multiple' => false,
                'itemClass' => base64_encode(Attribution::class), 'class' => base64_encode(Fonction::class)]),
            'value' => (string) $tresorier->getId(),
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([$plain->getId()], $this->fonctions());

        $url  = '/netBS/mass-updater/update-data';
        $page = $this->client->request('POST', $url, ['data' => json_encode([
            'updatedClass' => base64_encode(Attribution::class), 'updatedIds' => [$attribution->getId()],
        ])]);
        $this->assertResponseIsSuccessful();
        $values = $page->filter('form[name=form]')->form()->getPhpValues();
        $values['form']['items'][0]['fonction'] = $tresorier->getId();
        $this->client->request('POST', $url, $values);

        $this->assertSame([$plain->getId()], $this->fonctions());
        $this->assertResponseStatusCodeSame(422);
    }
}
