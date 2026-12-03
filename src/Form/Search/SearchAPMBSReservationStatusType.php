<?php

namespace App\Form\Search;

use App\Entity\APMBSReservation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Status filter of the reservation searcher. Left empty, the search falls back
 * to DEFAULT_STATUSES (see App\Binder\APMBSReservationStatusBinder).
 */
class SearchAPMBSReservationStatusType extends AbstractType
{
    /**
     * Pending and active reservations: everything not refused, cancelled or closed
     */
    const DEFAULT_STATUSES = [
        APMBSReservation::PENDING,
        APMBSReservation::MODIFICATION_PENDING,
        APMBSReservation::MODIFICATION_ACCEPTED,
        APMBSReservation::ACCEPTED,
        APMBSReservation::INVOICE_SENT,
    ];

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'required'    => false,
            'placeholder' => 'En attente et actives',
            'choices'     => [
                "En attente" => APMBSReservation::PENDING,
                "Accepté"    => APMBSReservation::ACCEPTED,
                "Refusé"     => APMBSReservation::REFUSED,
                "Annulé"     => APMBSReservation::CANCELLED,
                "Modification en attente" => APMBSReservation::MODIFICATION_PENDING,
                "Modification acceptée" => APMBSReservation::MODIFICATION_ACCEPTED,
                "Facture envoyée" => APMBSReservation::INVOICE_SENT,
                "Terminée" => APMBSReservation::CLOSED
            ],
        ]);
    }

    public function getParent()
    {
        return ChoiceType::class;
    }
}
