<?php

namespace Ovesco\FacturationBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Gedmo\Timestampable\Traits\TimestampableEntity;
use Genkgo\Camt\DTO\EntryTransactionDetail;
use NetBS\FichierBundle\Utils\Entity\RemarqueTrait;
use NetBS\FichierBundle\Utils\FichierHelper;
use Symfony\Component\Serializer\Annotation\Groups;

/**
 * Paiement
 */
#[ORM\Table(name: 'ovesco_facturation_paiements')]
#[ORM\Entity]
class Paiement
{
    use TimestampableEntity, RemarqueTrait;

    /**
     * @var int
     */
    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'AUTO')]
    protected $id;

    /**
     * @var float
     */
    #[Groups(['default'])]
    #[ORM\Column(name: 'montant', type: 'float')]
    protected $montant;

    /**
     * @var \DateTime
     */
    #[Groups(['default'])]
    #[ORM\Column(name: 'date', type: 'datetime')]
    protected $date;

    /**
     * @var Facture
     */
    #[Groups(['paiement_with_facture'])]
    #[ORM\ManyToOne(targetEntity: Facture::class, inversedBy: 'paiements')]
    protected $facture;

    /**
     * @var Compte
     */
    #[Groups(['paiement_with_compte'])]
    #[ORM\ManyToOne(targetEntity: Compte::class)]
    protected $compte;

    /**
     * @var string
     */
    #[ORM\Column(name: 'transactionDetails', type: 'text', nullable: true)]
    protected $transactionDetails;

    public function __construct()
    {
        $this->date = new \DateTime();
    }

    /**
     * Get id.
     *
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * Set montant.
     *
     * @param float $montant
     *
     * @return Paiement
     */
    public function setMontant($montant)
    {
        $this->montant = floatval($montant);

        return $this;
    }

    /**
     * Get montant.
     *
     * @return float
     */
    public function getMontant()
    {
        return $this->montant;
    }

    /**
     * Set facture.
     *
     * @param \Ovesco\FacturationBundle\Entity\Facture|null $facture
     *
     * @return Paiement
     */
    public function setFacture(?Facture $facture = null)
    {
        $this->facture = $facture;

        return $this;
    }

    /**
     * Get facture.
     *
     * @return \Ovesco\FacturationBundle\Entity\Facture|null
     */
    public function getFacture()
    {
        return $this->facture;
    }

    /**
     * @return Compte
     */
    public function getCompte()
    {
        return $this->compte;
    }

    /**
     * @param Compte $compte
     * @return Paiement
     */
    public function setCompte($compte)
    {
        $this->compte = $compte;
        return $this;
    }

    /**
     * @return \DateTime
     */
    public function getDate()
    {
        return $this->date;
    }

    /**
     * @param \DateTime $date
     * @return Paiement
     */
    public function setDate($date)
    {
        $this->date = $date;
        return $this;
    }

    /**
     * @return EntryTransactionDetail
     */
    public function getTransactionDetails($array = false)
    {
        if ($this->transactionDetails) {
            $result = unserialize($this->transactionDetails);
            return $array ? FichierHelper::arrayToString(FichierHelper::objectToArray($result)) : $result;
        }
        return null;
    }

    /**
     * @param EntryTransactionDetail $transactionDetails
     * @return Paiement
     */
    public function setTransactionDetails($transactionDetails)
    {
        $this->transactionDetails = serialize($transactionDetails);

        return $this;
    }

    /**
     * @return \DateTime|\DateTimeImmutable
     */
    public function getDateEffectivePaiement() {

        return $this->getTransactionDetails() && $this->getTransactionDetails()->getRelatedDates()
            ? $this->getTransactionDetails()->getRelatedDates()->getAcceptanceDateTime()
            : $this->date;
    }

    public function getInstructionId(): ?string
    {
        $details = $this->getTransactionDetails();

        return $details instanceof EntryTransactionDetail ? $details->getReference()?->getInstructionId() : null;
    }

    /**
     * Whether $other is the same bank transaction: by bank instruction id when
     * both have one, otherwise by amount and effective payment day.
     */
    public function isSamePaymentAs(Paiement $other): bool
    {
        $mine   = $this->getInstructionId();
        $theirs = $other->getInstructionId();
        if ($mine !== null && $theirs !== null) {
            return $mine === $theirs;
        }

        return round((float) $this->getMontant(), 2) === round((float) $other->getMontant(), 2)
            && $this->getDateEffectivePaiement()->format('Y-m-d') === $other->getDateEffectivePaiement()->format('Y-m-d');
    }

    public function __toString()
    {
        return "paiement_" . $this->getId();
    }
}
