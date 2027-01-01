<?php

namespace App\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Exporter\ExportBlob;
use NetBS\FichierBundle\Mapping\BaseAttribution;
use NetBS\FichierBundle\Mapping\BaseGroupe;
use NetBS\FichierBundle\Service\FichierConfig;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/** The export buttons of a groupe page: its members and those of its sub-groupes, in one click. */
class QuickExportController extends AbstractController
{
    #[Route('/etiquettes/groupe/{id}', name: 'sauvabelin.etiquettes.groupe')]
    public function etiquettesGroupeAction($id, Request $request, FichierConfig $config, EntityManagerInterface $em) {

        $groupe = $this->findGroupe($id, $config, $em, "Vous n'avez pas le droit d'imprimer des étiquettes pour ce groupe.");

        return $this->generateEtiquettes($request, $config, $groupe->getActivesRecursivesAttributions());
    }

    #[Route('/liste-rega/groupe/{id}', name: 'sauvabelin.liste_rega.groupe')]
    public function regaGroupeAction($id, Request $request, FichierConfig $config, EntityManagerInterface $em) {

        $groupe = $this->findGroupe($id, $config, $em, "Vous n'avez pas le droit de faire une liste REGA pour ce groupe.");

        return $this->export($request, $config, $groupe->getActivesRecursivesAttributions(), 'csv.rega', 'netbs.core.export.generate');
    }

    #[Route('/etiquettes/no-chef-groupe/{id}', name: 'sauvabelin.etiquettes.no_chef_groupe')]
    public function etiquettesNoChefsGroupeAction($id, Request $request, FichierConfig $config, EntityManagerInterface $em) {

        $groupe = $this->findGroupe($id, $config, $em, "Vous n'avez pas le droit d'imprimer des étiquettes pour ce groupe.");

        return $this->generateEtiquettes($request, $config, array_filter($groupe->getActivesRecursivesAttributions(),
            fn(BaseAttribution $attribution) => $attribution->getFonction()->getPoids() < 100));
    }

    private function findGroupe($id, FichierConfig $config, EntityManagerInterface $em, string $refusal): BaseGroupe {

        $groupe = $em->find($config->getGroupeClass(), $id);
        if(!$this->isGranted(CRUD::READ, $groupe))
            throw $this->createAccessDeniedException($refusal);

        return $groupe;
    }

    /** @param BaseAttribution[] $attributions */
    private function generateEtiquettes(Request $request, FichierConfig $config, array $attributions): RedirectResponse {

        return $this->export($request, $config, $attributions, 'pdf.etiquettes.v2', 'netbs.core.export.check_settings');
    }

    /**
     * The ids travel in the session: those of a large groupe would not fit in an address.
     *
     * @param BaseAttribution[] $attributions
     */
    private function export(Request $request, FichierConfig $config, array $attributions, string $exporter, string $route): RedirectResponse {

        $ids    = array_map(fn(BaseAttribution $attribution) => $attribution->getMembre()->getId(), $attributions);
        $blob   = new ExportBlob($config->getMembreClass(), array_values(array_unique($ids)), $exporter);
        $request->getSession()->set($blob->getKey(), serialize($blob));

        return $this->redirectToRoute($route, ['blobKey' => $blob->getKey()]);
    }
}
