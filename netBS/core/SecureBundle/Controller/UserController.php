<?php

namespace NetBS\SecureBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Block\CardBlock;
use NetBS\CoreBundle\Block\LayoutManager;
use NetBS\CoreBundle\Service\History;
use NetBS\SecureBundle\Event\UserPasswordChangeEvent;
use NetBS\SecureBundle\Form\ChangePasswordType;
use NetBS\SecureBundle\Form\UserType;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\Model\ChangePassword;
use NetBS\SecureBundle\Service\SecureConfig;
use NetBS\SecureBundle\Service\UserManager;
use NetBS\SecureBundle\TwoFactor\TwoFactorManager;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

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
    public function updateUserAction(Request $request, $id, UserManager $manager, TwoFactorManager $twoFactor) {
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

        return $this->render('@NetBSCore/generic/form.generic.twig', array(
            'header'    => "Modifier {$user->getLoginUsername()}",
            'form'      => $form->createView()
        ));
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

    #[Route('/user/my-account', name: 'netbs.secure.user.account_page')]
    public function accountPageAction(Request $request, UserManager $manager, LayoutManager $designer, EventDispatcherInterface $dispatcher, UserPasswordHasherInterface $encoder) {
        /** @var BaseUser $user */
        $user               = $this->getUser();
        $userForm           = $this->createForm(UserType::class, $user);
        $changePassword     = new ChangePassword();
        $changePasswordForm = $this->createForm(ChangePasswordType::class, $changePassword);

        $changePasswordForm->handleRequest($request);

        if($changePasswordForm->isSubmitted() && $changePasswordForm->isValid()) {

            $newPassword    = $changePassword->getNewPassword();
            $password       = $encoder->hashPassword($user, $newPassword);

            $user->setPassword($password);
            // Stamp the change so SessionInvalidationListener logs out the user's
            // other sessions (and invalidates the old remember-me cookie).
            if ($user instanceof BaseUser) {
                $user->setPasswordChangedAt(new \DateTimeImmutable());
            }
            $manager->updateUser($user);

            $dispatcher->dispatch(new UserPasswordChangeEvent($user, $newPassword), UserPasswordChangeEvent::NAME);

            $this->addFlash("success", "Mot de passe changé avec succès!");
            return $this->redirectToRoute('netbs.secure.user.account_page');
        }

        $config = $designer::configurator()
            ->addRow()
                ->pushColumn(4)
                    ->addRow()
                        ->pushColumn(12)
                            ->setBlock(CardBlock::class, [
                                'template'  => "@NetBSSecure/user/user_presentation.block.twig",
                                'title'     => 'Informations de compte',
                                'subtitle'  => 'Compte lié à ' . ($user->getMembre() ? $user->getMembre() : ' aucun membre'),
                                'params'    => [
                                    'userForm'  => $userForm->createView(),
                                    'user'      => $user,
                                ]
                            ])
                        ->close()
                    ->close()
                ->close()
                ->pushColumn(8)
                    ->addRow()
                        ->pushColumn(12)
                            ->setBlock(CardBlock::class, [
                                'template'  => '@NetBSSecure/user/user_change_password.block.twig',
                                'title'     => 'Changer de mot de passe',
                                'subtitle'  => 'Définir un nouveau mot de passe pour le compte',
                                'params'    => [
                                    'cpForm'    => $changePasswordForm->createView(),
                                ]
                            ])
                        ->close()
                    ->close()
                ->close()
            ->close();

        return $designer->renderResponse('netbs', $config, [
            'title' => 'Mon compte'
        ]);
    }
}
