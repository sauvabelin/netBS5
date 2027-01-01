<?php

namespace App\Controller;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Entity\CabaneTimePeriod;
use App\Entity\Intendant;
use App\Entity\ReservationLog;
use App\Form\APMBSReservationType;
use App\Form\CabaneTimePeriodType;
use App\Form\CabaneType;
use App\Form\IntendantType;
use App\Form\ModifyReservationType;
use App\Form\ReservationAcceptType;
use App\Form\ReservationMessageType;
use App\Form\SendInvoiceReservationType;
use App\Model\AcceptReservation;
use App\Model\ModifyReservation;
use App\Model\ReservationMessage;
use App\Model\SendInvoiceReservation;
use App\Service\APMBSFactureExporter;
use App\Service\GoogleCalendarManager;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Searcher\SearcherManager;
use NetBS\CoreBundle\Utils\Modal;
use Ovesco\FacturationBundle\Entity\Creance;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Sprain\SwissQrBill\Exception\InvalidQrBillDataException;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\RouterInterface;

#[Route('/apmbs')]
#[IsGranted('ROLE_APMBS')]
class APMBSController extends AbstractController
{
    #[Route('/cabanes/{id}', name: 'sauvabelin.apmbs.cabane')]
    public function cabaneAction(Cabane $cabane) {
        return $this->render('cabane/cabane_page.html.twig', [
            'cabane' => $cabane,
            'cabaneForm' => $this->createForm(CabaneType::class, $cabane)->createView(),
        ]);
    }

    public static function getHighlightColor(APMBSReservation $reservation) {
        $bgColor = ["#aaa6ff", "#1f18b5"];
        if ($reservation->getStatus() === APMBSReservation::PENDING) {
            $bgColor = ["#f8d4c2ff", "#c44a0e"];
        } else if ($reservation->getStatus() === APMBSReservation::ACCEPTED) {
            $bgColor = ["#b4ebd0ff", "#14834f"];
        } else if ($reservation->getStatus() === APMBSReservation::REFUSED) {
            $bgColor = ["#c8d8f0ff", "#6b7280"];
        } else if ($reservation->getStatus() === APMBSReservation::CANCELLED) {
            $bgColor = ["#c8d8f0ff", "#6b7280"];
        } else if ($reservation->getStatus() === APMBSReservation::MODIFICATION_PENDING) {
            $bgColor = ["#f8d4c2ff", "#c44a0e"];
        } else if ($reservation->getStatus() === APMBSReservation::MODIFICATION_ACCEPTED) {
            $bgColor = ["#b4ebd0ff", "#14834f"];
        }

        return $bgColor;
    }

    #[Route('/cabane/{id}/full-calendar-reservations', name: 'sauvabelin.apmbs.full_calendar_cabane_reservations')]
    public function cabaneFullCalendarReservationsAction(Cabane $cabane, Request $request, EntityManagerInterface $em, GoogleCalendarManager $gcm) {
        $start = new \DateTimeImmutable($request->query->get('start'));
        $end = new \DateTimeImmutable($request->query->get('end'));
        $highlight = $request->query->get('reservationId');
        $highlight = $highlight ? intval($highlight) : null;

        // No need to take larger range for google calendar
        $gcmReservations = $gcm->listReservations($cabane, $start, $end);
        $result = [];
        $foundHighlight = false;

        // Get all reservations matching google ones
        /** @var APMBSReservation[] $mappedReservations */
        $mappedReservations = $em->createQueryBuilder()
            ->select('r')
            ->from(APMBSReservation::class, 'r')
            ->where('r.gcEventId IN (:eventIds)')
            ->setParameter('eventIds', array_map(function($event) { return $event->getId(); }, $gcmReservations))
            ->getQuery()
            ->getResult();

        /** @var \Google\Service\Calendar\Event $gcmReservation */
        foreach ($gcmReservations as $gcmReservation) {
            $foundItem = null;
            foreach ($mappedReservations as $rrr) {
                if ($rrr->getGCEventId() === $gcmReservation->getId()) {
                    $foundItem = $rrr;
                    break;
                }
            }

            $bgColor = "#aaa6ff";
            $textColor = "black";
            $url = $gcmReservation->htmlLink;
            if ($foundItem) {
                $bgColor = self::getHighlightColor($foundItem)[0];
                $url = $this->generateUrl('sauvabelin.apmbs.reservation', ['id' => $foundItem->getId()]);
                if ("{$foundItem->getId()}" === "$highlight") {
                    $foundHighlight = true;
                    $textColor = "white";
                    $bgColor = self::getHighlightColor($foundItem)[1];
                }
            }

            $result[] = [
                'start' => (new \DateTimeImmutable($gcmReservation->start->dateTime ? $gcmReservation->start->dateTime : $gcmReservation->start->date))->format('c'),
                'end'   => (new \DateTimeImmutable($gcmReservation->end->dateTime ? $gcmReservation->end->dateTime : $gcmReservation->end->date))->format('c'),
                'title'   => $gcmReservation->summary,
                'backgroundColor' => $bgColor,
                'textColor' => $textColor,
                'url' => $url,
            ];
        }


        $qb = $em->createQueryBuilder();
        $reservations = $qb
            ->select('r')
            ->from(APMBSReservation::class, 'r')
            ->where('r.cabane = :cabane')
            ->andWhere('r.start >= :start')
            ->andWhere('r.end <= :end')
            ->andWhere(
                $qb->expr()->orX(
                    // Modification pending: removed from Google Calendar while the client decides
                    $qb->expr()->in('r.status', ':dbOnlyStatuses'),
                    $qb->expr()->eq('r.id', ':highlight')
                )
            )
            ->setParameter('cabane', $cabane)
            ->setParameter('dbOnlyStatuses', [APMBSReservation::PENDING, APMBSReservation::MODIFICATION_PENDING])

            // Take larger range to account for reservations that start before the range
            ->setParameter('start', $start->modify('-1 month'))
            ->setParameter('end', $end->modify('+1 month'))
            ->setParameter('highlight', $highlight)
            ->getQuery()
            ->getResult();

        /** @var APMBSReservation $reservation */
        foreach ($reservations as $reservation) {
            $textColor = "black";
            $bgColor = self::getHighlightColor($reservation)[0];
            if ("{$reservation->getId()}" === "$highlight") {
                if ($foundHighlight) {

                    // Already coming from google calendar events
                    continue;
                }
                $textColor = "white";
                $bgColor = self::getHighlightColor($reservation)[1];
            }

            $result[] = [
                'start' => $reservation->getStartInstant()->format('c'),
                'end'   => $reservation->getEndInstant()->format('c'),
                'title'   => $reservation->getTitle(),
                'backgroundColor' => $bgColor,
                'textColor' => $textColor,
                'url' => $this->generateUrl('sauvabelin.apmbs.reservation', ['id' => $reservation->getId()])
            ];
        }

        return $this->json($result);
    }

    #[Route('/cabane/edit/{id}', name: 'sauvabelin.apmbs.cabane_edit')]
    public function cabaneEditAction(Cabane $cabane, Request $request, EntityManagerInterface $em) {
        $form = $this->createForm(CabaneType::class, $cabane);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($cabane);
            $em->flush();
            $this->addFlash('success', 'Cabane enregistrée avec succès');
            return $this->redirectToRoute('sauvabelin.apmbs.cabane', ['id' => $cabane->getId()]);
        }
        return $this->render('cabane/cabane_form.html.twig', [
            'cabane' => $cabane,
            'cabaneForm' => $form->createView(),
        ]);
    }

    #[Route('/add-cabane', name: 'sauvabelin.apmbs.add_cabane')]
    public function addCabaneAction(Request $request, EntityManagerInterface $em) {
        $cabane = new Cabane();
        $form = $this->createForm(CabaneType::class, $cabane);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($cabane);
            $em->flush();
            $this->addFlash('success', 'Cabane enregistrée avec succès');
            return $this->redirectToRoute('sauvabelin.apmbs.cabane', ['id' => $cabane->getId()]);
        }

        return $this->render('@NetBSCore/generic/form.generic.twig', array(
            'header'    => 'Nouvelle Cabane',
            'subHeader' => "Enregistrer une nouvelle cabane dans le système",
            'form'  => $form->createView()
        ));
    }

    #[Route('/reservations', name: 'sauvabelin.apmbs.reservations')]
    public function reservationsAction(SearcherManager $searcher) {
        $instance = $searcher->bind(APMBSReservation::class);

        // Nothing submitted yet: run the search anyway so the default list shows on page view
        if (!$instance->getForm()->isSubmitted()) {
            $instance->getSearcher()->setForm($instance->getForm());
        }

        return $searcher->render($instance);
    }

    #[Route('/reservation/{id}', name: 'sauvabelin.apmbs.reservation')]
    public function viewReservationAction(APMBSReservation $reservation, GoogleCalendarManager $gcm) {
        $form = $this->createForm(APMBSReservationType::class, $reservation);
        $reservations = $gcm->listReservations($reservation->getCabane(), $reservation->getStartInstant(), $reservation->getEndInstant());
        $conflicts = array_filter($reservations, function($r) use ($reservation) {
            return $r->getId() !== $reservation->getGCEventId();
        });
        return $this->render('reservation/view.html.twig', [
            'reservation' => $reservation,
            'conflicts' => $conflicts,
            'reservationForm' => $form->createView(),
        ]);
    }


    #[Route('/time-periods', name: 'sauvabelin.apmbs.time_periods')]
    public function timePeriodAction(RouterInterface $router) {

        return $this->render('@NetBSFichier/generic/page_generic.html.twig', array(
            'list'      => 'app.cabane_time_period',
            'title'     => "Périodes de réservation définies",
            'subtitle'  => "Permet de définir des périodes de la journée réservables",
            'modalPath' => $router->generate('sauvabelin.apmbs.time_periods.modal_add')
        ));
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[Route('/time-period/modal/add', name: 'sauvabelin.apmbs.time_periods.modal_add')]
    public function addTimePeriodModalAction(Request $request, EntityManagerInterface $em) {
        $timePeriod = new CabaneTimePeriod();
        $form = $this->createForm(CabaneTimePeriodType::class, $timePeriod);

        $form->handleRequest($request);
        if($form->isSubmitted() && $form->isValid()) {
            $em->persist($form->getData());
            $em->flush();

            $this->addFlash('success', "Période enregistré");
            return Modal::refresh();
        }

        return $this->render('@NetBSFichier/generic/add_generic.modal.twig', [
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    #[Route('/intendants', name: 'sauvabelin.apmbs.intendants')]
    public function intendantsAction(RouterInterface $router) {

        return $this->render('@NetBSFichier/generic/page_generic.html.twig', array(
            'list'      => 'app.intendants',
            'title'     => "Intendants",
            'subtitle'  => "Les intendants de l'APMBS",
            'modalPath' => $router->generate('sauvabelin.apmbs.intendants.modal_add')
        ));
    }

    /**
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\Response
     */
    #[Route('/intendant/modal/add', name: 'sauvabelin.apmbs.intendants.modal_add')]
    public function addIntendantModalAction(Request $request, EntityManagerInterface $em) {
        $intendant = new Intendant();
        $form = $this->createForm(IntendantType::class, $intendant);

        $form->handleRequest($request);
        if($form->isSubmitted() && $form->isValid()) {
            $em->persist($form->getData());
            $em->flush();

            $this->addFlash('success', "Intendant enregistré");
            return Modal::refresh();
        }

        return $this->render('@NetBSFichier/generic/add_generic.modal.twig', [
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }
    
    #[Route('/reservation/{id}/modify', name: 'sauvabelin.apmbs.reservation.modify')]
    public function reservationModifyModalAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em, GoogleCalendarManager $gcm) {
        $modify = new ModifyReservation();
        $modify->start = $reservation->getStart();
        $modify->end = $reservation->getEnd();

        $form = $this->createForm(ModifyReservationType::class, $modify);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $log = new ReservationLog();
            $log->setUsername($this->getUser()->getUserIdentifier());
            $log->setReservation($reservation);

            $oldStart = $reservation->getStart();
            $oldEnd = $reservation->getEnd();
            $reservation->setStart($modify->start);
            $reservation->setEnd($modify->end);

            $log->setPayload([
                'message' => $modify->message,
                'oldStart' => $oldStart->format('d.m.Y H:i'),
                'oldEnd' => $oldEnd->format('d.m.Y H:i'),
                'newStart' => $reservation->getStart()->format('d.m.Y H:i'),
                'newEnd' => $reservation->getEnd()->format('d.m.Y H:i')
            ]);

            
            $gcm->deleteReservation($reservation);
            $reservation->setStatus(APMBSReservation::MODIFICATION_PENDING);
            $em->persist($reservation);
            $log->setAction(ReservationLog::MODIFY);
            $em->persist($log);
            $em->flush();

            $emailSent = $gcm->sendEmailToClient($reservation, 'Demande de réservation en attente', $modify->message, 'modification', [
                'oldStart' => $oldStart,
                'oldEnd' => $oldEnd,
            ]);
            $this->addFlash('success', $emailSent ? "Notification de modification envoyée" : "Modification enregistrée");
            $this->warnIfEmailFailed($emailSent);
            return Modal::refresh();
        }

        return $this->render('reservation/modify.modal.twig', [
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    #[Route('/reservation/{id}/accept', name: 'sauvabelin.apmbs.reservation.accept')]
    public function reservationAcceptModalAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em, GoogleCalendarManager $gcm) {
        $msg = new AcceptReservation();
        $form = $this->createForm(ReservationAcceptType::class, $msg, ['cabane' => $reservation->getCabane()]);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $log = new ReservationLog();
            $log->setUsername($this->getUser()->getUserIdentifier());
            $log->setReservation($reservation);
            $log->setPayload([
                'message' => $msg->message,
                'estimatedPrice' => $msg->estimatedPrice,
            ]);
            $log->setAction(ReservationLog::ACCEPTED);

            $reservation->setStatus(APMBSReservation::ACCEPTED);
            $reservation->setIntendantDebut($msg->intendantDebut);
            $reservation->setIntendantFin($msg->intendantFin);
            $reservation->setEstimatedPrice($msg->estimatedPrice);

            $gcm->updateReservation($reservation);
            $em->persist($reservation);
            $em->persist($log);
            $em->flush();

            $emailSent = $gcm->sendEmailToClient($reservation, 'Réservation validée', $msg->message);
            $this->addFlash('success', "Réservation validée");
            $this->warnIfEmailFailed($emailSent);
            return Modal::refresh();
        }

        return $this->render('reservation/message.modal.twig', [
            'title' => 'Valider',
            'type' => 'success',
            'alert' => "Vous allez valider cette réservation, ce qui entraînera son inscription dans l'agenda de la cabane et enverra un e-mail de confirmation au demandeur",
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    #[Route('/reservation/{id}/refuse', name: 'sauvabelin.apmbs.reservation.refuse')]
    public function reservationRefuseModalAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em, GoogleCalendarManager $gcm) {
        $msg = new ReservationMessage();
        $form = $this->createForm(ReservationMessageType::class, $msg);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $log = new ReservationLog();
            $log->setUsername($this->getUser()->getUserIdentifier());
            $log->setReservation($reservation);
            $log->setPayload(['message' => $msg->message]);
            $log->setAction(ReservationLog::REFUSED);

            $reservation->setStatus(APMBSReservation::REFUSED);
            $gcm->deleteReservation($reservation);
            $em->persist($reservation);
            $em->persist($log);
            $em->flush();
            
            $emailSent = $gcm->sendEmailToClient($reservation, 'Demande de réservation refusée', $msg->message);
            $this->addFlash('info', "Réservation refusée");
            $this->warnIfEmailFailed($emailSent);
            return Modal::refresh();
        }

        return $this->render('reservation/message.modal.twig', [
            'title' => 'Refuser',
            'type' => 'info',
            'alert' => "Vous allez valider refuser réservation ce qui enverra un e-mail d'information au demandeur",
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    #[Route('/reservation/{id}/cancel', name: 'sauvabelin.apmbs.reservation.cancel')]
    public function reservationCancelModalAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em, GoogleCalendarManager $gcm) {
        $msg = new ReservationMessage();
        $form = $this->createForm(ReservationMessageType::class, $msg);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $log = new ReservationLog();
            $log->setUsername($this->getUser()->getUserIdentifier());
            $log->setReservation($reservation);
            $log->setPayload(['message' => $msg->message]);
            $log->setAction(ReservationLog::CANCELLED);

            $reservation->setStatus(APMBSReservation::CANCELLED);
            $gcm->deleteReservation($reservation);
            $em->persist($reservation);
            $em->persist($log);
            $em->flush();

            $emailSent = $gcm->sendEmailToClient($reservation, 'Demande de réservation annulée', $msg->message);
            $this->addFlash('info', "Réservation annulée");
            $this->warnIfEmailFailed($emailSent);
            return Modal::refresh();
        }

        return $this->render('reservation/message.modal.twig', [
            'title' => 'Refuser',
            'type' => 'info',
            'alert' => "Vous allez annuler cette réservation, ce qui enverra un e-mail d'information au demandeur. L'annulation a lieu si le demandeur s'est trompé ou s'est rétracté",
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    #[Route('/reservation/{id}/close', name: 'sauvabelin.apmbs.reservation.close', methods: ['POST'])]
    public function closeAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em) {
        if (!$this->isCsrfTokenValid('reservation_close_' . $reservation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $log = new ReservationLog();
        $log->setUsername($this->getUser()->getUserIdentifier());
        $log->setReservation($reservation);
        $log->setPayload([]);
        $log->setAction(ReservationLog::CLOSED);

        $reservation->setStatus(APMBSReservation::CLOSED);
        $em->persist($reservation);
        $em->persist($log);
        $em->flush();

        $this->addFlash('info', "Réservation terminée");
        return $this->redirectToRoute('sauvabelin.apmbs.reservation', ['id' => $reservation->getId()]);
    }

    #[Route('/reservation/{id}/send-invoice', name: 'sauvabelin.apmbs.reservation.send-invoice')]
    public function reservationSendInvoiceAction(Request $request, APMBSReservation $reservation, EntityManagerInterface $em, GoogleCalendarManager $gcm, APMBSFactureExporter $invoicer, LoggerInterface $logger) {
        $data = new SendInvoiceReservation();
        $data->montant = $reservation->getEstimatedPrice();
        $data->date = $reservation->getEnd();
        $form = $this->createForm(SendInvoiceReservationType::class, $data);
        $form->handleRequest($request);

        if($form->isSubmitted() && $form->isValid()) {
            $reservation->setFinalPrice($data->montant);
            $log = new ReservationLog();
            $log->setAction(ReservationLog::INVOICE_SENT);
            $log->setUsername($this->getUser()->getUserIdentifier());
            $log->setReservation($reservation);
            $log->setPayload([
                'message' => $data->message,
                'montant' => $data->montant,
                'autreFraisDescription' => $data->autreFraisDescription,
                'autreFraisMontant' => $data->autreFraisMontant,
                'date' => $data->date->format('d.m.Y'),
            ]);

            $reservation->setStatus(APMBSReservation::INVOICE_SENT);
            $reservation->addLog($log);
            
            if ($data->autreFraisMontant) {
                $autreFrais = new Creance();
                $autreFrais->setTitre($data->autreFraisDescription ?: "Autres frais");
                $autreFrais->setMontant($data->autreFraisMontant);
                $autreFrais->setDate(new \DateTime());
            }

            try {
                $invoicePdf = $invoicer->generate([$reservation])->Output('S');
            } catch (InvalidQrBillDataException $e) {
                $logger->error('APMBS: invoice generation failed', ['reservation' => $reservation->getId(), 'exception' => $e]);
                $this->addFlash('error', "Erreur lors de la génération de la facture: " . $e->getMessage());
                return Modal::refresh();
            }

            $emailSent = $gcm->sendEmailToClient(
                $reservation,
                'Facture de réservation',
                $data->message, 'invoice',
                [
                    'autreFrais' => $data->autreFraisMontant ? [
                        'message' => $data->autreFraisDescription,
                        'montant' => $data->autreFraisMontant
                    ] : null,
                ],
                [
                    'file' => $invoicePdf,
                    'filename' => 'facture_apmbs.pdf',
                    'mimetype' => 'application/pdf'
                ]
            );

            // Sending the invoice is the whole action: if the email failed, don't mark it as sent
            if (!$emailSent) {
                $this->addFlash('error', "La facture n'a pas pu être envoyée par e-mail, merci de réessayer plus tard.");
                return Modal::refresh();
            }

            $reservation->setStatus(APMBSReservation::INVOICE_SENT);
            $em->persist($reservation);
            $em->persist($log);
            $em->flush();

            $this->addFlash('info', "Facture envoyée");
            return Modal::refresh();
        }

        return $this->render('reservation/send_invoice.modal.twig', [
            'title' => 'Envoyer la facture',
            'type' => 'info',
            'alert' => "Vous allez envoyer la facture de réservation au demandeur. Vous pouvez ajouter des frais supplémentaires à la facture",
            'form'  => $form->createView()
        ], Modal::renderModal($form));
    }

    /**
     * Emails never interrupt an action (see GoogleCalendarManager::sendEmailToClient): tell the intendant
     * when the client could not be notified, so they can contact them another way.
     */
    private function warnIfEmailFailed(bool $emailSent): void {
        if (!$emailSent) {
            $this->addFlash('warning', "L'e-mail au demandeur n'a pas pu être envoyé, merci de le contacter directement.");
        }
    }
}
