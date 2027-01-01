<?php

namespace NetBS\FichierBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Controller\MassUpdaterController;
use NetBS\CoreBundle\Service\History;
use NetBS\CoreBundle\Service\ListBridgeManager;
use NetBS\CoreBundle\Service\MassUpdaterManager;
use NetBS\CoreBundle\Utils\LargePost;
use NetBS\FichierBundle\Service\FichierConfig;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;


/**
 * Class MassUpdaterController
 */
#[Route('/mass')]
class MassAdderController extends MassUpdaterController
{
    protected $config;

    public function __construct(FichierConfig $config)
    {
        $this->config = $config;
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     */
    #[Route('/adder', name: 'netbs.fichier.mass.add')]
    #[IsGranted('ROLE_CREATE_EVERYWHERE')]
    public function dataCreateAction(Request $request, ListBridgeManager $bridges, MassUpdaterManager $mass, EntityManagerInterface $em, History $history) {
        if($request->getMethod() !== 'POST') {

            $this->addFlash('warning', "Opération  d'ajout interrompue, veuillez réessayer.");
            return $this->redirectToRoute('netbs.core.home.dashboard');
        }

        LargePost::unpack($request);

        $data       = json_decode($request->request->get('data'), true);
        $items      = [];


        if(!$request->request->has('form')) {

            $updatedClass   = $data[self::CLASS_KEY];

            if($updatedClass === 'attribution')        $updatedClass = $this->config->getAttributionClass();
            elseif($updatedClass === 'distinction')    $updatedClass = $this->config->getObtentionDistinctionClass();
            else throw $this->createAccessDeniedException();

            $ownerClass = base64_decode($data['ownerClass']);
            $ownerIds   = $data['ownerIds'];

            $owners     = $this->getMassItems($ownerClass, $ownerIds, $em);
            $membres    = $bridges->convertItems($owners, $this->config->getMembreClass());

            foreach($membres as $membre) {

                $item = new $updatedClass();
                $item->setMembre($membre);
                $items[] = $item;
            }
        }

        else {
            $updatedClass   = base64_decode($request->request->all('form')[self::CLASS_KEY]);
        }

        $formData   = [
            'items'         => $items,
            'updatedClass'  => base64_encode($updatedClass)
        ];

        return $this->handleUpdater($request, $formData, $mass->getUpdaterForClass($updatedClass), $em, $history, 'Ajouts rapides');
    }
}
