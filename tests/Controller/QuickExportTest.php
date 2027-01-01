<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BSGroupe;
use App\Entity\BSMembre;
use App\Tests\Support\FichierRowsTrait;
use App\Tests\Support\PdfTextTrait;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Service\ParameterManager;
use NetBS\FichierBundle\Entity\Adresse;
use NetBS\FichierBundle\Entity\Attribution;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Fonction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The export buttons of a groupe page: "Liste REGA", "Etiquettes", "Etiquettes sans chefs". */
final class QuickExportTest extends WebTestCase
{
    use FichierRowsTrait;
    use PdfTextTrait;
    use UserFactoryTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $groupe;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // keeps the transaction open between requests
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $troupe = $this->createGroupe($this->em, 'Troupe Export');
        $patrouille = (new BSGroupe())->setNom('Patrouille Export');
        $patrouille->setGroupeType($troupe->getGroupeType());
        $troupe->addEnfant($patrouille);
        $this->em->persist($patrouille);

        $scout = $this->createFonction($this->em, 'Scout export')->setPoids(10);
        $cp    = $this->createFonction($this->em, 'CP export')->setPoids(50);
        $chef  = $this->createFonction($this->em, 'Chef export')->setPoids(200);
        $this->attribution($this->persistMembre('Chefexport'), $troupe, $chef);
        $eclaireur = $this->persistMembre('Scoutexport');
        $this->attribution($eclaireur, $patrouille, $scout);
        $this->attribution($eclaireur, $patrouille, $cp);
        $this->em->flush();
        $this->em->clear();
        $this->groupe = $troupe->getId();
        // The label buttons are only on the page of an "unité".
        static::getContainer()->get(ParameterManager::class)->setValue('bs', 'groupe_categorie.unite_id', (string) $troupe->getGroupeType()->getGroupeCategorie()->getId());
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        static::getContainer()->get('cache.app')->clear(); // the setting above
        parent::tearDown();
    }

    private function persistMembre(string $nom): BSMembre
    {
        $membre = new BSMembre();
        $membre->setPrenom('Camille');
        $membre->setSexe('femme');
        $membre->setStatut(BSMembre::INSCRIT);
        $membre->setNaissance(new \DateTime('2012-03-04'));
        $membre->setInscription(new \DateTime('2020-01-01'));
        $famille = new Famille();
        $famille->setNom($nom);
        $famille->setContactInformation(new ContactInformation());
        $famille->addAdresse((new Adresse())->setRue('Chemin des Tests 1')->setNpa(1000)->setLocalite('Lausanne'));
        $famille->addMembre($membre);
        $this->em->persist($famille);

        return $membre;
    }

    private function attribution(BSMembre $membre, BSGroupe $groupe, Fonction $fonction): void
    {
        $attribution = new Attribution();
        $attribution->setMembre($membre);
        $attribution->setGroupe($groupe);
        $attribution->setFonction($fonction);
        $attribution->setDateDebut(new \DateTime('-1 year'));
        $this->em->persist($attribution);
    }

    private function loginAs(string ...$roles): void
    {
        $this->client->loginUser($this->persistUser($this->client, 'quick-export', roles: ['ROLE_USER', ...$roles]), 'netbs');
    }

    private function clickOnTheGroupePage(string $button): void
    {
        $this->loginAs('ROLE_READ_EVERYWHERE');
        $page = $this->client->request('GET', "/netBS/fichier/groupe/{$this->groupe}");
        $this->assertResponseIsSuccessful();
        $this->client->click($page->selectLink($button)->link());
        $this->assertResponseRedirects();
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
    }

    /** The PDF made from the settings page that the click led to. */
    private function etiquettes(): string
    {
        $this->client->request('GET', str_replace('check-settings', 'generate-export', $this->client->getRequest()->getPathInfo()));
        $this->assertResponseIsSuccessful();

        return implode($this->pdfPages($this->client->getInternalResponse()->getContent()));
    }

    public function test_liste_rega_has_one_line_per_membre(): void
    {
        $this->clickOnTheGroupePage('Liste REGA pour Troupe Export');

        $this->assertStringContainsString('.csv', $this->client->getResponse()->headers->get('Content-Disposition'));
        $csv = $this->client->getInternalResponse()->getContent();
        $this->assertSame(1, substr_count($csv, ';Chefexport;Camille;04.03.2012;'), $csv);
        $this->assertSame(1, substr_count($csv, ';Scoutexport;Camille;04.03.2012;'), $csv);
    }

    public function test_etiquettes_has_everyone(): void
    {
        $this->clickOnTheGroupePage('Etiquettes');

        $pdf = $this->etiquettes();
        $this->assertStringContainsString('Chefexport', $pdf);
        $this->assertSame(1, substr_count($pdf, 'Scoutexport'));
    }

    public function test_etiquettes_sans_chefs_leaves_the_chefs_out(): void
    {
        $this->clickOnTheGroupePage('Etiquettes sans chefs');

        $pdf = $this->etiquettes();
        $this->assertStringNotContainsString('Chefexport', $pdf);
        $this->assertSame(1, substr_count($pdf, 'Scoutexport'));
    }

    /** @dataProvider addresses */
    public function test_a_stranger_gets_nothing(string $address): void
    {
        $this->loginAs();

        $this->client->request('GET', "/netBS/bs/$address/{$this->groupe}");

        $this->assertResponseStatusCodeSame(403);
    }

    /** @return iterable<array{string}> */
    public static function addresses(): iterable
    {
        yield ['liste-rega/groupe'];
        yield ['etiquettes/groupe'];
        yield ['etiquettes/no-chef-groupe'];
    }
}
