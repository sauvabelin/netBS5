<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\Service\UserManager;
use NetBS\SecureBundle\TwoFactor\RecentAuthentication;
use NetBS\SecureBundle\TwoFactor\SecurityMailer;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Validator\Constraints as Assert;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * The account email on "Mon compte": changing it (the new address only replaces the current one
 * once the link mailed to it is opened) and verifying the current one.
 */
class EmailVerificationController extends AbstractController
{
    private const VERIFY_ROUTE = 'netbs.secure.account.email_verify';

    public function __construct(
        private readonly VerifyEmailHelperInterface $verifyEmail,
        private readonly SecurityMailer $mailer,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/user/my-account/email', name: 'netbs.secure.account.email_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, RecentAuthentication $recent, UserManager $users): Response
    {
        if ($redirect = $recent->requireRecent($request)) {
            return $redirect;
        }
        $user = $this->currentUser();

        $form = $this->container->get('form.factory')->createNamedBuilder('account_email')
            ->add('email', EmailType::class, [
                'label' => 'Nouvelle adresse email',
                'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 255)],
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $address = trim((string) $form->get('email')->getData());

            if (strcasecmp($address, (string) $user->getEmail()) === 0) {
                $form->get('email')->addError(new FormError("C'est déjà l'adresse de votre compte."));
            } elseif ($users->isEmailTakenByAnother($user, $address)) {
                $form->get('email')->addError(new FormError('Cette adresse email est déjà utilisée.'));
            } else {
                $user->setPendingEmail($address);
                $this->em->flush();
                $this->sendLink($user, $address);
                $this->logger->info('account.email_change_requested', ['user_id' => $user->getId()]);
                $this->addFlash('success', "Un lien de confirmation a été envoyé à $address. L'adresse sera changée quand vous l'ouvrirez.");

                return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
            }
        }

        return $this->render('@NetBSSecure/account/email_edit.html.twig', [
            'form' => $form->createView(),
            'user' => $user,
        ], new Response('', $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** Mails a verification link to the current, not yet verified, account address. */
    #[Route('/user/my-account/email/verifier', name: 'netbs.secure.account.email_send_verification', methods: ['POST'])]
    public function sendVerification(Request $request): Response
    {
        $user = $this->currentUser();

        if (!$this->isCsrfTokenValid('email_send_verification', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Le formulaire a expiré, veuillez réessayer.');
        } elseif ($user->getEmail() === null || $user->getEmail() === '') {
            $this->addFlash('warning', "Votre compte n'a pas d'adresse email.");
        } elseif ($user->isEmailVerified()) {
            $this->addFlash('info', 'Votre adresse email est déjà vérifiée.');
        } else {
            $this->sendLink($user, $user->getEmail());
            $this->addFlash('success', 'Un lien de vérification a été envoyé à ' . $user->getEmail() . '.');
        }

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    /** The link from the mail; only works for the logged-in account it was sent for. */
    #[Route('/user/my-account/email/confirmer', name: self::VERIFY_ROUTE, methods: ['GET'])]
    public function verify(Request $request, UserManager $users): Response
    {
        $user = $this->currentUser();
        $address = $request->query->getString('a');
        $isPending = $address !== '' && $address === $user->getPendingEmail();
        $isCurrent = $address !== '' && $address === $user->getEmail();

        if (!$isPending && !$isCurrent) {
            return $this->rejectLink($user, 'Ce lien ne correspond pas à une adresse en attente sur votre compte.');
        }

        try {
            $this->verifyEmail->validateEmailConfirmationFromRequest($request, (string) $user->getId(), $address);
        } catch (VerifyEmailExceptionInterface $e) {
            return $this->rejectLink($user, 'Ce lien est invalide ou a expiré. Demandez-en un nouveau.');
        }

        if ($isPending) {
            if ($users->isEmailTakenByAnother($user, $address)) {
                return $this->rejectLink($user, 'Cette adresse email est déjà utilisée.');
            }

            $oldEmail = $user->getEmail();
            $user->setEmail($address);
            $user->setPendingEmail(null);
            $user->markEmailVerified(new \DateTimeImmutable());
            $this->em->flush();
            $this->logger->info('account.email_changed', ['user_id' => $user->getId()]);
            if ($oldEmail !== null && $oldEmail !== '') {
                $this->mailer->sendNotice($user, SecurityMailer::EMAIL_CHANGED, $oldEmail);
            }
            $this->addFlash('success', "L'adresse email de votre compte est maintenant $address.");
        } else {
            $user->markEmailVerified(new \DateTimeImmutable());
            $this->em->flush();
            $this->logger->info('account.email_verified', ['user_id' => $user->getId()]);
            $this->addFlash('success', 'Votre adresse email est vérifiée.');
        }

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    private function sendLink(BaseUser $user, string $address): void
    {
        $signature = $this->verifyEmail->generateSignature(
            self::VERIFY_ROUTE,
            (string) $user->getId(),
            $address,
            ['a' => $address],
        );
        $this->mailer->sendVerificationLink($user, $address, $signature->getSignedUrl());
    }

    private function rejectLink(BaseUser $user, string $message): Response
    {
        $this->logger->info('account.email_link_rejected', ['user_id' => $user->getId()]);
        $this->addFlash('danger', $message);

        return $this->redirectToRoute(RecentAuthentication::ACCOUNT_ROUTE);
    }

    private function currentUser(): BaseUser
    {
        $user = $this->getUser();
        if (!$user instanceof BaseUser) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
