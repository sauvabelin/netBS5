<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use Doctrine\ORM\EntityManagerInterface;

/** A cabane and its reservations, in the database. */
trait APMBSReservationTrait
{
    private function persistCabane(EntityManagerInterface $em): Cabane
    {
        $cabane = new Cabane();
        $cabane->setNom('Cabane des tests');
        $cabane->setFromEmail('cabane@example.test');
        $cabane->setCalendarId('cabane-calendar@example.test');
        $cabane->setAvailabilityRule('[]');
        $em->persist($cabane);
        $em->flush();

        return $cabane;
    }

    private function persistReservation(EntityManagerInterface $em, Cabane $cabane, string $start, string $end): APMBSReservation
    {
        $reservation = new APMBSReservation();
        $reservation->setCabane($cabane);
        $reservation->setStart(new \DateTime($start));
        $reservation->setEnd(new \DateTime($end));
        $reservation->setPrenom('Camille');
        $reservation->setNom('Rochat');
        $reservation->setEmail('camille@example.test');
        $reservation->setPhone('021 000 00 00');
        $reservation->setUnite('Troupe des tests');
        $reservation->setRue('Chemin des Tests 1');
        $reservation->setNpa('1000');
        $reservation->setLocalite('Lausanne');
        $em->persist($reservation);
        $em->flush();

        return $reservation;
    }
}
