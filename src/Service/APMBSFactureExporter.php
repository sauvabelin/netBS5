<?php

namespace App\Service;

use App\Entity\APMBSReservation;
use App\Entity\ReservationLog;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Exporter\PDFPreviewer;
use NetBS\CoreBundle\Utils\StrUtil;
use Ovesco\FacturationBundle\Entity\Compte;
use Sprain\SwissQrBill\QrBill;
use Ovesco\FacturationBundle\Entity\FactureModel;
use Ovesco\FacturationBundle\Model\QrFactureConfig;
use Sprain\SwissQrBill\DataGroup\Element\CombinedAddress;
use Sprain\SwissQrBill\DataGroup\Element\CreditorInformation;
use Sprain\SwissQrBill\DataGroup\Element\PaymentAmountInformation;
use Sprain\SwissQrBill\DataGroup\Element\PaymentReference;
use Sprain\SwissQrBill\Reference\QrPaymentReferenceGenerator;

class APMBSFactureExporter
{
    const PART_HEIGHT = 105;
    const A4_HEIGHT = 297;
    const PAYMENT_WIDTH = 148;
    const DEBTOR_WIDTH = 62;
    const PART_MARGIN = 5;


    private $manager;

    public function __construct(EntityManagerInterface $manager)
    {
        $this->manager = $manager;
    }

    /**
     * Returns the exported item's class
     * @return string
     */
    public function getExportableClass()
    {
        return APMBSReservation::class;
    }

    /**
     * Returns this exporter category, IE pdf, excel...
     * @return string
     */
    public function getCategory()
    {
        return 'pdf';
    }


    /**
     * Returns a valid response to be returned directly
     * @param APMBSReservation[] $items
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    public function generate($items)
    {
        define('FPDF_FONTPATH', __DIR__ . '/Facture/fonts/');

        $config = new QrFactureConfig();
        $fpdf   = new \FPDF();
        $fpdf->SetLeftMargin($config->margeGauche);
        $fpdf->SetRightMargin($config->margeGauche);
        $fpdf->SetTopMargin($config->margeHaut);
        $fpdf->SetAutoPageBreak(true, 0);
        $fpdf->AddFont('OpenSans', '', 'OpenSans-Regular.php');
        $fpdf->AddFont('OpenSans', 'B', 'OpenSans-Bold.php');
        $fpdf->AddFont('Arial', '', 'arial.php');
        $fpdf->AddFont('Arial', 'B', 'arialbd.php');


        foreach($items as $reservation)
            $this->printFacture($reservation, $fpdf);

        return $fpdf;
    }

    private function getModel() {

        $models = $this->manager->getRepository(FactureModel::class)
            ->createQueryBuilder('m')->orderBy('m.poids', 'DESC')->getQuery()->getResult();

        /** @var FactureModel $item */
        foreach($models as $item)
            if ($item->getName() === 'APMBS')
                return $item;

        return $models[0];
    }

    /**
     * @return Compte|null
     */
    private function getCompteToUse() {
        return $this->manager->getRepository(Compte::class)->findOneBy(['nom' => 'APMBS']);
    }

    private function getLatestLog($reservation, $type) {
        $logItem = null;
        foreach ($reservation->getLogs() as $log) {
            if ($log->getAction() === $type) {
                if (!$logItem || $log->getCreatedAt() > $logItem->getCreatedAt()) {
                    $logItem = $log;
                }
            }
        }
        return $logItem;
    }

    private function getAmountDetails(APMBSReservation $reservation) {
        $creances = [
            [
                'amount' => $reservation->getFinalPrice(),
                'message' => $reservation->getCabane()->getNom() . " - " . $reservation->getStart()->format('d.m.Y') . " au " . $reservation->getEnd()->format('d.m.Y'),
            ]
        ];

        // Find latest sendInvoice log item
        $logItem = $this->getLatestLog($reservation, ReservationLog::INVOICE_SENT);
        if ($logItem) {
            $payload = json_decode($logItem->getPayload(), true);
            if (isset($payload['autreFraisMontant']) && isset($payload['autreFraisDescription'])) {
                $creances[] = [
                    'amount' => $payload['autreFraisMontant'],
                    'message' => $payload['autreFraisDescription']
                ];
            }
        }

        return $creances;
    }

    private function getInvoiceDate(APMBSReservation $reservation) {
        $logItem = $this->getLatestLog($reservation, ReservationLog::INVOICE_SENT);
        if ($logItem) {
            $payload = json_decode($logItem->getPayload(), true);
            return $payload['date'];
        }
        return $reservation->getEnd()->format('d.m.Y');
    }

    private function printFacture(APMBSReservation $reservation, \FPDF $fpdf) {

        $config = new QrFactureConfig();
        $model = $this->getModel($reservation);
        $date = $reservation->getEnd();
        $fpdf->AddPage();
        $fpdf->Image(__DIR__ . '/Facture/logo.png', 15, 20, 16, 16);
        $fpdf->SetFont('OpenSans', 'B', 10);

        // Print adresse
        $fpdf->SetXY(35, 17);
        $fpdf->Cell(50, 10, $model->getGroupName());

        $fpdf->SetFont('OpenSans', '', 9);
        $fpdf->SetXY(35, 21);
        $fpdf->Cell(50, 10, StrUtil::toLatin1($model->getRue()));

        $fpdf->SetXY(35, 25);
        $fpdf->Cell(50, 10, StrUtil::toLatin1($model->getNpaVille()));

        $fpdf->SetXY(35, 29);
        $fpdf->Cell(50, 10, StrUtil::toLatin1("Suisse"));

        // Print date and destinataire
        $fpdf->SetXY(130, 17);
        $printDate = $this->getInvoiceDate($reservation);
        $fpdf->Cell(50, 10, StrUtil::toLatin1($model->getCityFrom() . " le $printDate"));

        $adresseIndex = 0;
        $title = $reservation->getPrenom() . " " . $reservation->getNom();

        if ($adresseIndex === 0) {
            $fpdf->SetXY($config->adresseLeft, $config->adresseTop + 4*$adresseIndex++);
            $fpdf->Cell(50, 10, StrUtil::toLatin1($title));
        }

        $fpdf->SetXY($config->adresseLeft, $config->adresseTop + 4*$adresseIndex++);
        $fpdf->Cell(50, 10, StrUtil::toLatin1($reservation->getRue()));

        $fpdf->SetXY($config->adresseLeft, $config->adresseTop + 4*$adresseIndex++);
        $fpdf->Cell(50, 10, $reservation->getNpa() . " " . StrUtil::toLatin1($reservation->getLocalite()));

        // Print title
        $fpdf->SetXY(15, 60);
        $fpdf->SetFont('OpenSans', 'B', 10);
        $fpdf->Cell(0, 10, StrUtil::toLatin1(strtoupper(StrUtil::removeAccents($model->getTitre()))));

        $fpdf->SetXY(15.2, 65);
        $fpdf->SetFont('OpenSans', '', 7);
        $fpdf->Cell(20, 10, 'N/Ref : ' . $reservation->getId());

        $fpdf->SetXY(15, 75);
        $fpdf->SetFontSize(10);
        $fpdf->MultiCell(0, $config->interligne, StrUtil::toLatin1($model->getTopDescription()), 0);
        $currentY = $fpdf->GetY() + 2;

        $fpdf->SetFontSize(9);
        $creances = $this->getAmountDetails($reservation);
        $total = 0;

        foreach ($creances as $i => $creance) {
            $this->printCreanceLine($fpdf, $currentY, $i, $creance['message'], $creance['amount']);
            $total += $creance['amount'];
        }

        if (count($creances) > 1) {
            $this->printCreanceLine($fpdf, $currentY, count($creances), "Total", $total, true);
        }

        $currentY = $fpdf->GetY() + $config->interligne*2;

        $fpdf->SetFontSize(10);
        $fpdf->SetXY(15, $currentY);
        $fpdf->MultiCell(0, $config->interligne, StrUtil::toLatin1($model->getBottomSalutations()));

        // Signature
        $fpdf->SetXY(130, $fpdf->GetY() + $config->interligne);
        $fpdf->Cell(50, 10, StrUtil::toLatin1($model->getSignataire()));

        $this->printDetails($reservation, $fpdf);
    }

    private function printCreanceLine(\FPDF $fpdf, $baseY, $i, $titre, $montant, $bold = false) {

        if($bold) {
            $fpdf->SetFont('OpenSans', 'B');
        }

        $fpdf->SetXY(15, $baseY + ($i*6));
        $fpdf->Cell(0, 6, StrUtil::toLatin1($titre), 1);

        $fpdf->SetXY(170, $baseY + ($i*6));
        $montant = number_format($montant, 2, '.', "'");
        $fpdf->Cell(0, 6, 'CHF ' . $montant, 'L', 'ln', 'R');

        if($bold) {
            $fpdf->SetFont('OpenSans', '');
        }
    }

        protected function printDetails(APMBSReservation $reservation, \FPDF $fpdf) {

        $qrData = $this->getQRData($reservation);
        $this->printReceiptPart($reservation, $qrData, $fpdf);
        $this->printPaymentPart($reservation, $qrData, $fpdf);
    }

    private function printReceiptPart(APMBSReservation $reservation, QrBill $qrData, \FPDF $fpdf) {

        $top = self::A4_HEIGHT - self::PART_HEIGHT;
        $margin = self::PART_MARGIN;
        $left = 0 + $margin;

        $fpdf->SetXY(0, $top);
        // $fpdf->Cell(self::DEBTOR_WIDTH, self::PART_HEIGHT, '', $this->getConfiguration()->border);

        $compte = $this->getCompteToUse();

        // TITRE
        $fpdf->SetXY($left, $top + $margin);
        $fpdf->SetFont('Arial', 'B', 11);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 7, StrUtil::toLatin1('Récépissé'));

        // payable to
        $fpdf->SetXY($left, $top + $margin + 7);
        $fpdf->SetFont('Arial', 'B', 6);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 5, StrUtil::toLatin1('Compte / Payable à'));


        $fpdf->SetXY($left, $top + $margin + 11);
        $fpdf->SetFont('Arial', '', 8);
        $fpdf->MultiCell(self::DEBTOR_WIDTH - 2*$margin, 4, implode("\n", [
            StrUtil::toLatin1($compte->getQrIban()),
            StrUtil::toLatin1($compte->getLine1()),
            StrUtil::toLatin1($compte->getLine2()),
            StrUtil::toLatin1($compte->getLine3()),
        ]));

        // Reference
        $fpdf->SetXY($left, $top + $margin + 28);
        $fpdf->SetFont('Arial', 'B', 6);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 9, StrUtil::toLatin1('Référence'));
        $fpdf->SetXY($left, $top + $margin + 34);
        $fpdf->SetFont('Arial', '', 8);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 4, $qrData->getPaymentReference()->getFormattedReference());

        // Payable by
        $fpdf->SetXY($left, $top + $margin + 38);
        $fpdf->SetFont('Arial', 'B', 6);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 9, 'Payable par');

        $fpdf->SetXY($left, $top + $margin + 44);
        $fpdf->SetFont('Arial', '', 8);
        $fpdf->MultiCell(self::DEBTOR_WIDTH - 2*$margin, 4, implode("\n", [
            StrUtil::toLatin1($reservation->getPrenom() . " " . $reservation->getNom()),
            StrUtil::toLatin1($reservation->getRue()),
            StrUtil::toLatin1($reservation->getNpa() . ' ' . $reservation->getLocalite())
        ]));

        // Currency
        $fpdf->SetXY($left, $top + 7 + 56 + $margin);
        $fpdf->SetFont('Arial', 'B', 6);
        $fpdf->Cell(11, 5, 'Monnaie');
        $fpdf->SetXY($left + 11, $top + 7 + 56 + $margin);
        $fpdf->Cell(10, 5, 'Montant');

        $fpdf->SetXY($left, $top + 7 + 56 + $margin + 4);
        $fpdf->SetFont('Arial', '', 8);
        $fpdf->Cell(12, 5, 'CHF');

        $fpdf->SetXY($left + 11, $top + 7 + 56 + $margin + 4);
        $fpdf->Cell(12, 5, number_format($qrData->getPaymentAmountInformation()->getAmount(), 2, '.', ''));

        // Acceptance point
        $fpdf->SetFont('Arial', 'B', 6);
        $fpdf->SetXY($left, $top + $margin + 7 + 56 + 14);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 5, StrUtil::toLatin1('Point de dépôt'), 0, 0, 'R');
    }

    private function printPaymentPart(APMBSReservation $reservation, QrBill $qrData, \FPDF $fpdf) {

        $top = self::A4_HEIGHT - self::PART_HEIGHT;
        $margin = self::PART_MARGIN;
        $left = self::DEBTOR_WIDTH + $margin;

        $fpdf->SetDrawColor(0,0,0);
        $fpdf->SetXY(self::DEBTOR_WIDTH, $top);
        // $fpdf->Cell(self::PAYMENT_WIDTH, self::PART_HEIGHT, '', $this->getConfiguration()->border);

        $compte = $this->getCompteToUse();

        $fpdf->SetXY($left, $top + $margin);
        $fpdf->SetFont('Arial', 'B', 11);
        $fpdf->Cell(self::DEBTOR_WIDTH - 2*$margin, 7, 'Section paiement');

        // Print qr
        $fpdf->Image($qrData->getQrCode('png')->getDataUri('png'), $left, $top + 2*$margin + 7, 46, 46, 'png');

        // Montant
        $fpdf->SetXY($left, $top + 3*$margin + 7 + 46);
        $fpdf->SetFont('Arial', 'B', 8);
        $fpdf->Cell(14, 5, 'Monnaie');
        $fpdf->SetXY($left + 14, $top + 3*$margin + 7 + 46);
        $fpdf->Cell(10, 5, 'Montant');

        $fpdf->SetXY($left, $top + 3*$margin + 7 + 46 + 5);
        $fpdf->SetFont('Arial', '', 10);
        $fpdf->Cell(12, 5, 'CHF');

        $fpdf->SetXY($left + 14, $top + 3*$margin + 7 + 46 + 5);
        $fpdf->Cell(12, 5, number_format($qrData->getPaymentAmountInformation()->getAmount(), 2, '.', ''));

        // More information
        $sleft = $left + 51;
        $fpdf->SetXY($sleft, $top + $margin);
        $fpdf->SetFont('Arial', 'B', 8);
        $fpdf->Cell(14, 5, StrUtil::toLatin1('Compte / Payable à'));

        // address
        $fpdf->SetXY($sleft, $top + $margin + 5);
        $fpdf->SetFont('Arial', '', 10);
        $fpdf->MultiCell(87, 5, implode("\n", [
            $compte->getQrIban(),
            StrUtil::toLatin1($compte->getLine1()),
            StrUtil::toLatin1($compte->getLine2()),
            StrUtil::toLatin1($compte->getLine3()),
        ]));

        // Référence
        $fpdf->SetXY($sleft, $top + $margin + 25);
        $fpdf->SetFont('Arial', 'B', 8);
        $fpdf->Cell(87, 11, StrUtil::toLatin1('Référence'));
        $fpdf->SetXY($sleft, $top + $margin + 33);
        $fpdf->SetFont('Arial', '', 10);
        $fpdf->Cell(87, 4, $qrData->getPaymentReference()->getFormattedReference());

        // Informations additionnelles
        $fpdf->SetXY($sleft, $top + $margin + 36);
        $fpdf->SetFont('Arial', 'B', 8);
        $fpdf->Cell(87, 11, StrUtil::toLatin1('Informations supplémentaires'));
        $fpdf->SetXY($sleft, $top + $margin + 44);
        $fpdf->SetFont('Arial', '', 10);
        $fpdf->Cell(87, 4, StrUtil::toLatin1("Facture n. " . $reservation->getId()));

        // Payable by
        $fpdf->SetXY($sleft, $top + $margin + 48);
        $fpdf->SetFont('Arial', 'B', 8);
        $fpdf->Cell(87, 11, 'Payable par');

        // address
        $fpdf->SetXY($sleft, $top + $margin + 56);
        $fpdf->SetFont('Arial', '', 10);
        $fpdf->MultiCell(87, 5, implode("\n", [
            StrUtil::toLatin1($reservation->getPrenom() . " " . $reservation->getNom()),
            StrUtil::toLatin1($reservation->getRue()),
            StrUtil::toLatin1($reservation->getNpa() . " " . $reservation->getLocalite()),
        ]));
    }

    private function getQRData(APMBSReservation $reservation) {


        $qrBill = QrBill::create();
        $qrBill->setCreditor(CombinedAddress::create(
            $this->getCompteToUse()->getLine1(),
            $this->getCompteToUse()->getLine2(),
            $this->getCompteToUse()->getLine3(),
            'CH'
        ));

        $qrBill->setCreditorInformation(CreditorInformation::create($this->getCompteToUse()->getQrIban()));

        $qrBill->setUltimateDebtor(CombinedAddress::create(
            $reservation->getPrenom() . " " . $reservation->getNom(),
            $reservation->getRue(),
            $reservation->getNpa() . ' ' . $reservation->getLocalite(),
            'CH'
        ));

        $creances = $this->getAmountDetails($reservation);
        $total = 0;
        foreach ($creances as $creance) {
            $total += $creance['amount'];
        }

        $qrBill->setPaymentAmountInformation(PaymentAmountInformation::create('CHF', $total));

        $refNum = QrPaymentReferenceGenerator::generate(null, $reservation->getId());
        $qrBill->setPaymentReference(PaymentReference::create(PaymentReference::TYPE_QR, $refNum));

        return $qrBill;
    }

    /**
     * If the rendered file can be previewed, return the used
     * previewer class
     * @return string
     */
    public function getPreviewer()
    {
        return PDFPreviewer::class;
    }

    private function toMois($mois) {
        return (['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre',
            'Octobre', 'Novembre', 'Décembre'])[intval($mois) - 1];
    }
}
