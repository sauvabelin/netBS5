<?php

namespace App\Controller;

use NetBS\CoreBundle\Utils\Modal;
use App\Entity\BSUser;
use App\Form\AdminChangePasswordType;
use App\Model\AdminChangePassword;
use App\Service\UserManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Class UserController
 * @package App\Controller
 */
#[Route('/user')]
class UserController extends AbstractController
{
    // The page shows initial passwords.
    #[IsGranted('ROLE_SG')]
    #[Route('/latest-accounts', name: 'sauvabelin.user.latest_created')]
    public function latestCreatedAction() {

        return $this->render('user/last_created_accounts.html.twig');
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    // Changing *another* account's password is an admin-only operation: this
    // endpoint is reached only from the ROLE_ADMIN-gated user list, and its
    // sibling user-management actions live under ^/netBS/secure (ROLE_ADMIN).
    // It sits under ^/netBS/bs though, which only requires ROLE_USER, so the
    // guard has to be explicit here or any logged-in user could reset anyone's
    // password.
    #[IsGranted('ROLE_ADMIN')]
    #[Route('/user/admin-change-password/{id}', name: 'sauvabelin.user.admin_change_password_modal')]
    public function modalAdminChangePasswordAction(Request $request, $id, UserManager $manager) {
        /** @var BSUser $user */
        $user       = $manager->find($id);
        $form       = $this->createForm(AdminChangePasswordType::class, new AdminChangePassword());

        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {

            /** @var AdminChangePassword $data */
            $data   = $form->getData();

            // The admin decides whether the user must still pick their own password.
            $user->setNewPasswordRequired($data->isForceChange());
            $manager->forgetInitialPassword($user);

            $user->setPassword($manager->encodePassword($user, $data->getPassword()));
            // Stamp the change so SessionInvalidationListener logs out the target
            // user's other sessions (and invalidates their old remember-me cookie).
            if ($user instanceof BSUser) {
                $user->setPasswordChangedAt(new \DateTimeImmutable());
            }
            $manager->updateUser($user);

            return Modal::ack("Mot de passe modifié");
        }

        return $this->render('user/change_password.modal.twig', [
            'title' => 'Changer un mot de passe',
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }
}
