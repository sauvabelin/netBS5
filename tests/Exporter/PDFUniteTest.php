<?php

declare(strict_types=1);

namespace App\Tests\Exporter;

use App\Entity\BSGroupe;
use App\Exporter\PDFUnite;
use App\Tests\Support\InMemoryFichierTrait;
use App\Tests\Support\PdfTextTrait;
use NetBS\FichierBundle\Entity\Adresse;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Telephone;
use NetBS\FichierBundle\Service\FichierConfig;
use PHPUnit\Framework\TestCase;

final class PDFUniteTest extends TestCase
{
    use InMemoryFichierTrait;
    use PdfTextTrait;

    private int $id = 0;

    private function unite(string $nom, int $membres, ?BSGroupe $parent = null): BSGroupe
    {
        $groupe = $this->groupe(++$this->id, null, $parent);
        $groupe->setNom($nom);

        for ($i = 1; $i <= $membres; $i++) {
            $adresse = new Adresse();
            $adresse->setRue("Rue de l'Été $i")->setNpa(1000)->setLocalite('Lausanne');
            $famille = new Famille();
            $famille->setNom("Dupré$i");
            $famille->setContactInformation(new ContactInformation());
            $famille->addAdresse($adresse);
            $famille->addTelephone(new Telephone('0791112233'));
            $membre = $this->membre(++$this->id);
            $membre->setPrenom('Marie-Antoinette Élisabeth Joséphine');
            $membre->setNaissance(new \DateTime('2012-03-04'));
            $membre->setContactInformation(new ContactInformation());
            $famille->addMembre($membre);
            $this->attribute($membre, $groupe, $this->fonction(++$this->id));
        }

        return $groupe;
    }

    /** The text of the PDF, page by page. */
    private function pages(BSGroupe $groupe): array
    {
        $response = (new PDFUnite($this->createMock(FichierConfig::class)))->export([$groupe]);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        return $this->pdfPages($response->getContent());
    }

    public function test_it_lists_the_unite_and_its_open_sub_groupes(): void
    {
        $troupe = $this->unite('Berisal', 1);
        $this->unite('Élan', 2, $troupe);
        $this->unite('Dissoute', 1, $troupe)->setValidity(BSGroupe::FERME);

        $pages = $this->pages($troupe);

        $this->assertCount(1, $pages);
        foreach (['Liste de Berisal', 'EM', 'Élan', 'Dupré2', '04.03.2012', "Rue de l'Été 1", 'Lausanne', '079 111 22 33', 'Total: 3 membres'] as $text)
            $this->assertStringContainsString("($text)", $pages[0]);
        $this->assertStringNotContainsString('Dissoute', $pages[0]);
    }

    public function test_a_membre_with_two_fonctions_is_listed_and_counted_once(): void
    {
        $troupe = $this->unite('Berisal', 3);
        $last   = $troupe->getActivesAttributions()[2]->getMembre();
        $this->attribute($last, $troupe, $this->fonction(++$this->id, 200));

        $text = $this->pages($troupe)[0];

        $this->assertSame(1, substr_count($text, '(Dupré3)'));
        $this->assertLessThan(strpos($text, '(Dupré1)'), strpos($text, '(Dupré3)'), 'at the place of the highest fonction');
        $this->assertStringContainsString('(Total: 3 membres)', $text);
    }

    public function test_a_membre_of_two_sections_is_listed_in_both_and_counted_once(): void
    {
        $troupe = $this->unite('Berisal', 1);
        $elan   = $this->unite('Élan', 2, $troupe);
        $this->attribute($troupe->getActivesAttributions()[0]->getMembre(), $elan, $this->fonction(++$this->id));

        $text = $this->pages($troupe)[0];

        $this->assertSame(4, substr_count($text, '(Marie-Antoinette)'));
        $this->assertStringContainsString('(Total: 3 membres)', $text);
    }

    public function test_long_values_wrap_and_long_lists_continue_on_the_next_page(): void
    {
        $pages = $this->pages($this->unite('Berisal', 60));

        $this->assertCount(2, $pages);
        $this->assertStringContainsString('(Marie-Antoinette)', $pages[0]);
        $this->assertStringContainsString('(Élisabeth Joséphine)', $pages[0]);
        $this->assertSame(60, substr_count(implode($pages), '(Marie-Antoinette)'));
        $this->assertStringContainsString('(Total: 60 membres)', $pages[1]);
    }
}
