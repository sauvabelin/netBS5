<?php

namespace NetBS\FichierBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Block\LayoutManager;
use NetBS\CoreBundle\Block\Model\Tab;
use NetBS\CoreBundle\Block\CardBlock;
use NetBS\CoreBundle\Block\TabsCardBlock;
use NetBS\CoreBundle\Block\TemplateBlock;
use NetBS\CoreBundle\Event\RemoveMembreEvent;
use NetBS\CoreBundle\Exceptions\UserConstraintException;
use NetBS\CoreBundle\Searcher\SearcherManager;
use NetBS\CoreBundle\Service\DynamicListManager;
use NetBS\CoreBundle\Service\ExporterManager;
use NetBS\FichierBundle\Form\Personne\MembreType;
use NetBS\FichierBundle\Mapping\BaseMembre;
use NetBS\FichierBundle\Service\FichierConfig;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Class MembreController
 */
#[Route('/membre')]
class MembreController extends AbstractController
{
    protected $config;

    public function __construct(FichierConfig $config)
    {
        $this->config = $config;
    }

    /**
     * @param int $id
     * @return Response
     */
    #[Route('/page/{id}', name: 'netbs.fichier.membre.page_membre')]
    public function pageMembreAction($id, ExporterManager $exporterManager, EntityManagerInterface $em, LayoutManager $designer, DynamicListManager $dynamics) {

        // "mailing.*" exporters target a whole audience selection; irrelevant on a single-member page.
        $exporters  = array_filter(
            $exporterManager->getExportersForClass($this->config->getMembreClass()),
            fn($exporter) => !str_starts_with($exporter->getAlias(), 'mailing.')
        );

        /** @var BaseMembre $membre */
        $membre     = $em->find($this->config->getMembreClass(), $id);
        $form       = $this->createForm(MembreType::class, $membre)->createView();

        if(!$membre)
            throw $this->createNotFoundException();

        if(!$this->isGranted(CRUD::READ, $membre))
            throw $this->createAccessDeniedException("Accès à la page de {$membre->getFullName()} refusé");

        $lists = $dynamics->getAvailableLists($this->config->getMembreClass());
        $config = $designer::configurator()
            ->addRow()
                ->pushColumn(3)
                    ->addRow()
                        ->pushColumn(12)
                            ->setBlock(CardBlock::class, [
                                'template'  => "@NetBSFichier/membre/presentation.block.twig",
                                'title'     => $membre->__toString(),
                                'subtitle'  => ($attr = $membre->getActiveAttribution()) ? $attr : null,
                                'params'    => [
                                    'form'  => $form
                            ]])
                        ->close()
                    ->close()
                    ->addRow()
                        ->pushColumn(12)
                            ->setBlock(TemplateBlock::class, [
                                'template'  => '@NetBSFichier/block/membre_links.block.twig',
                                'params'    => [
                                    'membre'        => $membre,
                                    'lists'         => $lists,
                                    'exporters'     => $exporters,
                                    'exportClass'   => base64_encode($this->config->getMembreClass()),
                                ]
                            ])
                        ->close()
                    ->close()
                ->close()
                ->pushColumn(9)
                    ->addRow()
                        ->pushColumn(12)
                            ->setBlock(TabsCardBlock::class, ['tabs' => [
                                new Tab('Contact', '@NetBSFichier/block/tabs/sendable_contact.tab.twig', [
                                    'item'          => $membre,
                                    'idealOwner'    => $membre->getFamille()
                                ]),
                                new Tab($membre, '@NetBSFichier/block/tabs/editable_contact.tab.twig', [
                                    'item'  => $membre,
                                    'form'  => $form
                                ]),
                                new Tab('Attributions et distinctions', '@NetBSFichier/block/tabs/attributions_distinctions.tab.twig', [
                                    'membre'    => $membre
                                ])
                            ]])
                        ->close()
                    ->close()
                ->close()
            ->close();

        return $designer->renderResponse('netbs', $config, [
            'title' => $membre->__toString(),
            'item'  => $membre
        ]);
    }


    /**
     * @return Response
     */
    #[Route('/search', name: 'netbs.fichier.membre.search')]
    #[IsGranted('ROLE_READ_EVERYWHERE')]
    public function searchMembreAction(SearcherManager $searcher) {
        $instance = $searcher->bind($this->config->getMembreClass());
        return $searcher->render($instance);
    }

    #[Route('/remove/{id}', name: 'netbs.fichier.membre.remove', methods: ['POST'])]
    public function removeMembreAction($id, EventDispatcherInterface $dispatcher, EntityManagerInterface $em) {

        if(!$this->isGranted('ROLE_SG'))
            throw $this->createAccessDeniedException("Opération refusée!");

        $membre = $em->find($this->config->getMembreClass(), $id);
        if (!$membre)
            throw $this->createNotFoundException();

        // Listeners delete linked data as they go, so a later refusal must undo it all
        $em->getConnection()->beginTransaction();
        try {
            $dispatcher->dispatch(new RemoveMembreEvent($membre, $em), RemoveMembreEvent::NAME);
            $em->remove($membre);
            $em->flush();
            $em->getConnection()->commit();
            $this->addFlash('success', 'Membre supprimé');
        } catch (UserConstraintException $e) {
            $em->getConnection()->rollBack();
            $em->clear();
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('netbs.core.home.dashboard');
    }
}
