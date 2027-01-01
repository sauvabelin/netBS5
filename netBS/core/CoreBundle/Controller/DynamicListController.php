<?php

namespace NetBS\CoreBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\CoreBundle\Form\DynamicListShareType;
use NetBS\CoreBundle\Form\DynamicListType;
use NetBS\CoreBundle\Service\DynamicListManager;
use NetBS\CoreBundle\Utils\LargePost;
use NetBS\CoreBundle\Utils\Modal;
use NetBS\SecureBundle\Service\SecureConfig;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class DynamicListController
 */
#[Route('/dynamic-list')]
class DynamicListController extends AbstractController
{
    #[Route('/manage/lists', name: 'netbs.core.dynamics_list.manage_lists')]
    public function manageListsAction(DynamicListManager $dynamics) {
        return $this->render('@NetBSCore/dynamics/manage_dynamic_lists.html.twig', array(
            'lists' => $dynamics->getCurrentUserLists(),
            'shares' => $dynamics->getCurrentSharedLists(),
        ));
    }

    /**
     * @param Request $request
     * @param DynamicList $list
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    #[Route('/remove-items/{id}', name: 'netbs.core.dynamics_list.remove_items', methods: ['POST'])]
    public function removeElementFromListAction(Request $request, DynamicList $list, EntityManagerInterface $em) {

        $ids    = json_decode($request->request->get('data'), true)['removed_ids'];
        $ids    = array_map(function($id) {return intval($id);}, $ids);

        if(!$this->isGranted(CRUD::UPDATE, $list))
            throw $this->createAccessDeniedException();

        foreach($list->getItems() as $item)
            if(in_array($item->getId(), $ids))
                $list->removeItem($item);

        $em->persist($list);
        $em->flush();

        $this->addFlash("info", count($ids) . " éléments retirés de la liste");
        return $this->redirectToRoute('netbs.core.dynamics_list.manage_list', array('id' => $list->getId()));
    }

    /**
     * @param Request $request
     * @param DynamicList $list
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    #[Route('/remove-share/{id}', name: 'netbs.core.dynamics_list.remove_share', methods: ['POST'])]
    public function removeShareFromListAction(Request $request, DynamicList $list, EntityManagerInterface $em) {
        $id = $request->query->get('userid');
        if (!$id) {
            throw $this->createAccessDeniedException('No identifier provided');
        }


        if(!$this->isGranted(CRUD::UPDATE, $list))
            throw $this->createAccessDeniedException();

        // On trouve l'utilisateur
        $users = array_filter($list->getShares(), function ($u) use ($id) {
            return $u->getId() === intval($id);
        });

        if (count($users) === 1) {
            $user = array_shift($users);
            $list->removeShare($user);
            $this->addFlash("info", "L'accès de " . $user->__toString() . " a été retiré");
        }

        $em->persist($list);
        $em->flush();

        return $this->redirectToRoute('netbs.core.dynamics_list.manage_list', array('id' => $list->getId()));
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[Route('/modal/add-share-to-list/{id}', name: 'netbs.core.dynamic_list.modal_add_share')]
    public function addShareModalAction(Request $request, DynamicList $list, EntityManagerInterface $em) {

        if(!$this->isGranted(CRUD::UPDATE, $list))
            throw $this->createAccessDeniedException();

        $form = $this->createForm(DynamicListShareType::class, $list);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $em->persist($form->getData());
            $em->flush();

            $this->addFlash('info', 'Partages ajoutés');
            return Modal::refresh();
        }

        return $this->render('@NetBSCore/dynamics/create.modal.twig', [
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    /**
     * @param DynamicList $list
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    #[Route('/remove/list/{id}', name: 'netbs.core.dynamics_list.remove_list', methods: ['POST'])]
    public function removeListAction(DynamicList $list, EntityManagerInterface $em) {

        if(!$this->isGranted(CRUD::DELETE, $list))
            throw $this->createAccessDeniedException();

        $list->clearShares();
        $em->remove($list);
        $em->flush();

        return $this->redirectToRoute('netbs.core.dynamics_list.manage_lists');
    }

    /**
     * @param DynamicList $list
     * @return \Symfony\Component\HttpFoundation\Response
     * @throws \NetBS\ListBundle\Exceptions\ListModelNotFoundException
     */
    #[Route('/manage/{id}', name: 'netbs.core.dynamics_list.manage_list')]
    public function manageListAction(DynamicList $list, DynamicListManager $manager) {

        if(!$this->isGranted(CRUD::READ, $list))
            throw $this->createAccessDeniedException();

        $model      = $manager->getModelForClass($list->getItemsClass());
        $form       = $this->createForm(DynamicListType::class, $list);

        return $this->render('@NetBSCore/dynamics/manage_dynamic_list.html.twig', array(
            'model'     => $model,
            'form'      => $form->createView(),
            'list'      => $list
        ));
    }

    /**
     * @param Request $request
     * @return DynamicList|null|object
     */
    #[Route('/items/direct-add', name: 'netbs.core.dynamics_list.items_add')]
    public function addItemsToList(Request $request, DynamicListManager $dynamics, EntityManagerInterface $em) {

        $listId     = $request->request->get('listId');
        $listItems  = LargePost::ids($request, 'selectedIds');
        $itemsClass = base64_decode($request->request->get('itemsClass'));

        return $this->successResponse($this->performListAddage($listId, $listItems, $itemsClass, $em, $dynamics));
    }

    protected function performListAddage($listId, $listItems, $itemsClass, $em, $dynamics) {
        $list       = $em->getRepository(DynamicList::class)
            ->findOneBy(array(
                'owner' => $this->getUser(),
                'id'    => $listId
            ));

        if($list === null)
            throw $this->createNotFoundException("Aucune liste avec cet identifiant trouvé pour l'utilisateur courant!");

        if(!$this->isGranted(CRUD::UPDATE, $list))
            throw $this->createAccessDeniedException();

        if(is_array($listItems)) {

            foreach ($listItems as $itemId) {

                $item = $em->getRepository($itemsClass)->find($itemId);

                if($item !== NULL)
                    $dynamics->addItemToList($item, $list);
            }

            $em->persist($list);
            $em->flush();
        }

        return $list;

    }



    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[Route('/modal/add-list', name: 'netbs.core.dynamic_list.modal_add')]
    public function addListModalAction(Request $request, DynamicListManager $dynamics) {

        $encoded    = $request->request->get('itemClass');
        $class      = $encoded ? base64_decode($encoded) : null;

        $list       = new DynamicList();
        $form       = $this->createForm(DynamicListType::class, $list, [
            'itemClass' => $class,
        ]);

        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {

            $list = $dynamics->saveNewList($form->getData());

            $this->addFlash("info", "Liste {$list->getName()} créée avec succès!");
            return $this->json([
                'listId' =>$list->getId(),
                'class'  => $list->getItemsClass()
            ], 202);
        }

        return $this->render('@NetBSCore/dynamics/create.modal.twig', [
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    protected function successResponse(DynamicList $list) {

        return $this->json([
            'id'    => $list->getId(),
            'name'  => $list->getName(),
            'count' => count($list->getItems())
        ]);
    }
}
