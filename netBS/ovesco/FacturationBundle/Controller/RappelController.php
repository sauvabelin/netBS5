<?php

namespace Ovesco\FacturationBundle\Controller;

use Ovesco\FacturationBundle\Util\IdList;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Utils\LargePost;
use NetBS\CoreBundle\Utils\Modal;
use Ovesco\FacturationBundle\Entity\Facture;
use Ovesco\FacturationBundle\Entity\Rappel;
use Ovesco\FacturationBundle\Form\MassRappelType;
use Ovesco\FacturationBundle\Model\MassRappel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class RappelController
 * @package Ovesco\FacturationBundle\Controller
 */
#[Route('/rappel')]
class RappelController extends AbstractController
{
    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     * @throws \Exception
     */
    #[Route('/modal-add', name: 'ovesco.facturation.rappel.add_modal')]
    public function addModalAction(Request $request, EntityManagerInterface $em) {

        $mass = new MassRappel();
        $mass->setSelectedIds(IdList::encode(LargePost::ids($request, 'selectedIds')));
        $form = $this->createForm(MassRappelType::class, $mass);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {

            $selectedIds    = IdList::decode($mass->getSelectedIds());

            foreach($selectedIds as $selectedId) {

                $facture = $em->find(Facture::class, $selectedId);
                if (!$facture) throw new \Exception("Facture $selectedId introuvable!");
                $rappel = new Rappel();
                $rappel->setDate($mass->getDate());
                $facture->addRappel($rappel);
                $facture->setFactureModel($mass->getFactureModel());
                $em->persist($rappel);
            }

            $em->flush();
            $this->addFlash("success", count($selectedIds) . " rappels ajoutés");
            return Modal::refresh();
        }

        return $this->render('@NetBSFichier/generic/add_generic.modal.twig', [
            'form'      => $form->createView(),
        ], Modal::renderModal($form));

    }
}
