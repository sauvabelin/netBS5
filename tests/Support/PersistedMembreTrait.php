<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\BSMembre;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\FichierBundle\Entity\Adresse;
use NetBS\FichierBundle\Entity\ContactInformation;
use NetBS\FichierBundle\Entity\Famille;

/** For tests that roll their transaction back: nothing here is removed afterwards. */
trait PersistedMembreTrait
{
    /** A membre, alone in a famille that has an address. Flush to save it. */
    private function persistMembre(EntityManagerInterface $em, string $nom): BSMembre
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
        $em->persist($famille);

        return $membre;
    }
}
