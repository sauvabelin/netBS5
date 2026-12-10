<?php

namespace NetBS\SecureBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Service\History;
use NetBS\SecureBundle\Form\UserType;
use NetBS\SecureBundle\Service\SecureConfig;
use NetBS\SecureBundle\Service\UserManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorStatus;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Class UserController
 * @package NetBS\SecureBundle\Controller
 */
class UserController extends AbstractController
{
    #[Route('/user/list', name: 'netbs.secure.user.list_users')]
    public function listUsersAction(Request $request) {

        $username = $request->query->get('username') ?: null;
        return $this->render('@NetBSSecure/user/list_users.html.twig', [
            'username' => $username
        ]);
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\RedirectResponse|\Symfony\Component\HttpFoundation\Response
     */
    #[Route('/user/edit/{id}', name: 'netbs.secure.user.edit_user')]
    public function updateUserAction(Request $request, $id, UserManager $manager, TwoFactorManager $twoFactor, TwoFactorStatus $status) {
        $user       = $manager->find($id) ?? throw $this->createNotFoundException();
        $oldEmail   = $user->getEmail();
        $form       = $this->createForm(UserType::class, $user, ['operation' => CRUD::UPDATE]);

        $form->handleRequest($request);
        if($form->isSubmitted() && $form->isValid()) {

            $user   = $form->getData();

            $manager->updateUser($user);
            // An address set by an admin is unverified: email codes stop, and the user is told at the old one.
            $twoFactor->onAdminEmailChange($user, $oldEmail, $this->getUser());
            $this->addFlash("success", "{$user->getLoginUsername()} mis à jour");
            return $this->redirectToRoute('netbs.secure.user.list_users');
        }

        return $this->render('@NetBSSecure/user/edit_user.html.twig', [
            'header'    => "Modifier {$user->getLoginUsername()}",
            'form'      => $form->createView(),
            'user'      => $user,
            'two_factor_methods' => $status->methods($user),
            'remaining_codes'    => $status->remainingBackupCodes($user),
        ], new Response('', $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** Clears every 2FA method, the backup codes and trusted browsers; the user is told by email. */
    #[Route('/user/{id}/reset-2fa', name: 'netbs.secure.user.reset_two_factor', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function resetTwoFactorAction(Request $request, int $id, UserManager $manager, TwoFactorManager $twoFactor): Response
    {
        $user = $manager->find($id) ?? throw $this->createNotFoundException();

        if (!$this->isCsrfTokenValid('reset_two_factor_' . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Le formulaire a expiré, veuillez réessayer.');
        } else {
            $twoFactor->adminReset($user, $this->getUser());
            $this->addFlash('success', "Validation en deux étapes de {$user->getLoginUsername()} réinitialisée.");
        }

        return $this->redirectToRoute('netbs.secure.user.edit_user', ['id' => $id]);
    }

    /**
     * @param $id
     * @return \Symfony\Component\HttpFoundation\RedirectResponse
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     * @throws \Doctrine\ORM\TransactionRequiredException
     */
    #[Route('/user/delete/{id}', name: 'netbs.secure.user.delete_user', methods: ['POST'])]
    public function deleteUserAction($id, SecureConfig $secureConfig, UserManager $manager, EntityManagerInterface $em, History $history) {

        $user           = $em->find($secureConfig->getUserClass(), $id) ?? throw $this->createNotFoundException();

        try {
            $manager->deleteUser($user);
            $this->addFlash('success', 'Utilisateur supprimé');
        } catch (\ErrorException $e) {
            $this->addFlash('danger', $e->getMessage());
        }

        return $history->getPreviousRoute() ?? $this->redirectToRoute('netbs.secure.user.list_users');
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[Route('/user/add', name: 'netbs.secure.user.add_user')]
    public function addUserAction(Request $request, SecureConfig $config, UserManager $manager) {
        $user       = $config->createUser();
        $form       = $this->createForm(UserType::class, $user);

        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {

            $user       = $form->getData();
            $password   = $manager->encodePassword($user, $user->getPassword());

            $user->setPassword($password);
            $manager->createUser($user);

            $this->addFlash("success", "Utilisateur {$user->getLoginUsername()} ajouté!");
            return $this->redirectToRoute("netbs.secure.user.list_users");
        }

        $status = $form->isSubmitted() && !$form->isValid()
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK;

        return $this->render('@NetBSCore/generic/form.generic.twig', array(
            'header'    => 'Nouvel utilisateur',
            'subHeader' => "Ajouter un utilisateur manuellement",
            'form'  => $form->createView()
        ), new Response('', $status));
    }
}
