<?php

declare(strict_types=1);

namespace App\Tests\Exporter;

use App\Entity\BSGroupe;
use App\Exporter\PDFUnite;
use App\Tests\Support\InMemoryFichierTrait;
use NetBS\FichierBundle\Entity\Adresse;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Famille;
use NetBS\FichierBundle\Entity\Telephone;
use NetBS\FichierBundle\Service\FichierConfig;
use PHPUnit\Framework\TestCase;

final class PDFUniteTest extends TestCase
{
    use InMemoryFichierTrait;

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
        $this->assertStringStartsWith('%PDF-', $response->getContent());

        preg_match_all('/stream\n(.*?)\nendstream/s', $response->getContent(), $streams);
        $texts = array_map(fn ($stream) => mb_convert_encoding((string) @gzuncompress($stream), 'UTF-8', 'ISO-8859-1'), $streams[1]);

        return array_values(array_filter($texts, fn ($text) => str_contains($text, ' Tj')));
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
