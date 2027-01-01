<?php

namespace App\Exporter;

use NetBS\CoreBundle\Model\ExporterInterface;
use NetBS\CoreBundle\Utils\DateFormat;
use NetBS\CoreBundle\Utils\StrUtil;
use NetBS\FichierBundle\Mapping\BaseAttribution;
use NetBS\FichierBundle\Mapping\BaseGroupe;
use NetBS\FichierBundle\Mapping\BaseMembre;
use NetBS\FichierBundle\Service\FichierConfig;
use Symfony\Component\HttpFoundation\Response;

class PDFUnite implements ExporterInterface
{
    /** Column widths in mm. */
    private const COLUMNS = [
        'Nom' => 30, 'Prénom' => 30, 'Naissance' => 19, 'Rue' => 44, 'Npa' => 12, 'Localité' => 31, 'Téléphone' => 24,
    ];

    private $config;

    public function __construct(FichierConfig $config)
    {
        $this->config   = $config;
    }

    /**
     * Returns an alias representing this exporter
     * @return string
     */
    public function getAlias()
    {
        return "pdf.unite";
    }

    /**
     * Returns the exported item's class
     * @return string
     */
    public function getExportableClass()
    {
        return $this->config->getGroupeClass();
    }

    /**
     * Returns a displayable name of this exporter
     * @return string
     */
    public function getName()
    {
        return "Liste d'unité";
    }

    private function orderSection(BaseGroupe $groupe) {

        $attributions   = $groupe->getActivesAttributions();
        usort($attributions, BaseAttribution::getSortFunction());

        return array_map(function(BaseAttribution $attribution) {
            return $attribution->getMembre();
        }, $attributions);
    }

    public function getCategory()
    {
        return 'pdf';
    }

    /**
     * @param BaseGroupe[] $items
     */
    public function export($items)
    {
        $unite      = $items[0];
        $sections   = [];

        /** @var BaseGroupe $groupe */
        foreach(array_merge([$unite], $unite->getEnfants()->toArray()) as $groupe)
            if($groupe->getValidity() === BaseGroupe::OUVERT)
                $sections[] = ['groupe' => $groupe, 'membres' => $this->orderSection($groupe)];

        $pdf = new \FPDF();
        $pdf->SetCreator('netBS');
        $pdf->SetAuthor('netBS');
        $pdf->SetTitle("Liste d'unité", true);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddPage();

        $this->title($pdf, 'Liste de ' . $unite->getNom(), 13);

        foreach($sections as $i => $section) {

            // A section starts with its title, header and first row on the same page.
            if($pdf->GetY() > 255)
                $pdf->AddPage();

            if(count($sections) > 1)
                $this->title($pdf, $i === 0 ? 'EM' : $section['groupe']->getNom(), 11);

            $this->row($pdf, array_keys(self::COLUMNS), 9, 'B');
            foreach($section['membres'] as $membre)
                $this->row($pdf, $this->cells($membre), 8);

            $pdf->Ln(8);
        }

        $this->title($pdf, 'Total: ' . array_sum(array_map(fn($section) => count($section['membres']), $sections)) . ' membres', 8);

        return new Response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf'
        ]);
    }

    private function cells(BaseMembre $membre): array
    {
        $adresse = $membre->getSendableAdresse();

        return [
            $membre->getFamille()->getNom(),
            $membre->getPrenom(),
            $membre->getNaissance()?->format(DateFormat::DATE),
            $adresse?->getRue(),
            $adresse?->getNpa(),
            $adresse?->getLocalite(),
            $membre->getSendableTelephone()?->getTelephone(),
        ];
    }

    private function title(\FPDF $pdf, string $text, float $size): void
    {
        $pdf->SetFont('Arial', 'B', $size);
        $pdf->Cell(0, 10, StrUtil::toLatin1($text), 0, 1);
    }

    private function row(\FPDF $pdf, array $cells, float $size, string $style = ''): void
    {
        $pdf->SetFont('Arial', $style, $size);

        $widths = array_values(self::COLUMNS);
        $lines  = array_map(fn($text, $width) => $this->wrap($pdf, StrUtil::toLatin1((string) $text), $width - 2), $cells, $widths);

        for($line = 0; $line < max(array_map('count', $lines)); $line++) {
            foreach($widths as $i => $width)
                $pdf->Cell($width, 3.6, $lines[$i][$line] ?? '');
            $pdf->Ln();
        }
    }

    /** @return string[] */
    private function wrap(\FPDF $pdf, string $text, float $width): array
    {
        $lines = [''];
        foreach(explode(' ', $text) as $word) {
            $longer = ltrim(end($lines) . ' ' . $word);
            if(end($lines) === '' || $pdf->GetStringWidth($longer) <= $width)
                $lines[array_key_last($lines)] = $longer;
            else
                $lines[] = $word;
        }

        return $lines;
    }
}
