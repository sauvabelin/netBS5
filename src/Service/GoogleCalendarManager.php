<?php

namespace App\Service;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\Calendar\Event;
use Google_Client;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

class GoogleCalendarManager {

    /**
     * Email template (templates/emails/<name>.html.twig) sent for each reservation status
     */
    private const STATUS_EMAIL_TEMPLATES = [
        APMBSReservation::PENDING               => 'pending',
        APMBSReservation::MODIFICATION_PENDING  => 'modification',
        APMBSReservation::MODIFICATION_ACCEPTED => 'modification_accepted',
        APMBSReservation::ACCEPTED              => 'accepted',
        APMBSReservation::REFUSED               => 'refused',
        APMBSReservation::CANCELLED             => 'cancelled',
        APMBSReservation::INVOICE_SENT          => 'invoice',
    ];

    /**
     * @var \Google\Service\Calendar
     */
    private $service;

    /**
     * @var EntityManagerInterface
     */
    private $em;

    /**
     * @var MailerInterface
     */
    private $mailer;

    /**
     * @var LoggerInterface
     */
    private $logger;

    public function __construct($serviceAccountJson, EntityManagerInterface $em, MailerInterface $mailer, LoggerInterface $logger)
    {
        $client = new \Google\Client();
        $client->setAuthConfig($serviceAccountJson);
        $client->setScopes(\Google\Service\Calendar::CALENDAR_EVENTS);
        $this->service = new \Google\Service\Calendar($client);
        $this->em = $em;
        $this->mailer = $mailer;
        $this->logger = $logger;
    }

    public function removeReservation(APMBSReservation $reservation) {
        if ($reservation->getGCEventId()) {
            $this->service->events->delete(
                $reservation->getCabane()->getCalendarId(),
                $reservation->getGCEventId()
            );
        }
    }

    /**
     * Sends a reservation email to the client, then a copy to the cabane's address.
     *
     * Never throws: the action that triggered the email (status change, log...) is already done or must
     * go on, so a mailer or template failure is logged instead of breaking it.
     *
     * @param string|null $state reservation status (defaults to the current one) or template name,
     *                           which selects the template in templates/emails/
     * @return bool whether the email (to the client, or to the APMBS for the copy) was sent
     */
    public function sendEmailToClient(APMBSReservation $reservation, $title, $message = null, $state = null, array $data = [], $attachment = null, $toApmbs = false): bool {

        if (!$state) {
            $state = $reservation->getStatus();
        }

        $tplName = self::STATUS_EMAIL_TEMPLATES[$state] ?? $state;

        try {
            $to = $toApmbs ? $reservation->getCabane()->getFromEmail() : $reservation->getEmail();
            $subject = $toApmbs ? "suivi res. {$reservation->getId()}" : "[APMBS {$reservation->getId()}] - $title";

            $email = (new TemplatedEmail())
                ->from(new Address($reservation->getCabane()->getFromEmail(), "APMBS {$reservation->getCabane()->getNom()}"))
                ->to(new Address($to))
                ->subject($subject)
                ->htmlTemplate("emails/$tplName.html.twig")
                ->context(array_merge($data, [
                    'reservation' => $reservation,
                    'message' => $message,
                    'toApmbs' => $toApmbs,
                ]));

            if ($attachment) {
                $email = $email->attach(
                    $attachment['file'],
                    $attachment['filename'],
                    $attachment['mimetype']
                );
            }

            $this->mailer->send($email);
        } catch (\Throwable $e) {
            $this->logger->error('APMBS: failed to send reservation email', [
                'reservation' => $reservation->getId(),
                'template'    => $tplName,
                'toApmbs'     => $toApmbs,
                'exception'   => $e,
            ]);

            return false;
        }

        if (!$toApmbs) {
            // A failed copy is logged but doesn't change the result: the client did get their email
            $this->sendEmailToClient($reservation, $title, $message, $state, $data, $attachment, true);
        }

        return true;
    }

    public function listCalendarEvents(string $calendarId, \DateTimeInterface $start, \DateTimeInterface $end): array {
        $events = $this->service->events->listEvents($calendarId, $this->listEventsParams($start, $end));
        return $this->mapEventsToArray($events->getItems());
    }

    /**
     * Batched version of listCalendarEvents: fetches all calendars in a single HTTP round-trip.
     *
     * @param string[] $calendarIds
     * @return array<string, array> map of calendarId => events[]. Failing calendars are returned as empty arrays.
     */
    public function listCalendarEventsBatch(array $calendarIds, \DateTimeInterface $start, \DateTimeInterface $end): array {
        if (empty($calendarIds)) {
            return [];
        }

        $client = $this->service->getClient();
        $client->setUseBatch(true);

        try {
            $batch  = $this->service->createBatch();
            $params = $this->listEventsParams($start, $end);
            foreach ($calendarIds as $calId) {
                $request = $this->service->events->listEvents($calId, $params);
                $batch->add($request, $calId);
            }
            $responses = $batch->execute();
        } finally {
            $client->setUseBatch(false);
        }

        $result = [];
        foreach ($calendarIds as $calId) {
            $response = $responses["response-$calId"] ?? null;
            $result[$calId] = $response instanceof \Google\Service\Calendar\Events
                ? $this->mapEventsToArray($response->getItems())
                : [];
        }
        return $result;
    }

    private function listEventsParams(\DateTimeInterface $start, \DateTimeInterface $end): array {
        return [
            'maxResults'   => 2500,
            'singleEvents' => true,
            'orderBy'      => 'startTime',
            'timeMin'      => $start->format('c'),
            'timeMax'      => $end->format('c'),
        ];
    }

    private function mapEventsToArray(array $items): array {
        $result = [];
        foreach ($items as $event) {
            $eventStart = $event->getStart()->getDateTime() ?: $event->getStart()->getDate();
            $eventEnd   = $event->getEnd()->getDateTime() ?: $event->getEnd()->getDate();

            $result[] = [
                'title' => $event->getSummary(),
                'start' => $eventStart,
                'end'   => $eventEnd,
                'url'   => $event->getHtmlLink(),
                'extendedProps' => [
                    'description' => $event->getDescription(),
                    'location'    => $event->getLocation(),
                ],
            ];
        }
        return $result;
    }

    public function listReservations(Cabane $cabane, $start = null, $end = null) {
        $month = intval(date('m'));
        $year = date('Y');
        $timeMin = $start ? $start : (new \DateTimeImmutable($year . '-' . $month . '-01'));
        $timeMax = $end ? $end : $timeMin->modify('+1 months');
        $events = $this->service->events->listEvents($cabane->getCalendarId(), [
            'maxResults' => 2500,
            'singleEvents' => true,
            'orderBy' => 'startTime',
            // Lower bound (exclusive) for an event's end time to filter by
            'timeMin' => $timeMin->format('c'),

            // Upper bound (exclusive) for an event's start time to filter by
            'timeMax' => $timeMax->format('c')
        ]);
 
        return $events->getItems();
    }

    public function googleEventToJSON($events) {

        // Try to find corresponding database reservations if any
        $dbReservations = $this->em->getRepository(APMBSReservation::class)->createQueryBuilder('r')
            ->where('r.gcEventId IN (:ids)')
            ->setParameter('ids', array_map(function($event) {
                return $event->getId();
            }, $events))
            ->getQuery()
            ->execute();

        $res = [];
        /** @var Event $event */
        foreach ($events as $event) {
            $start = $event->getStart()->getDateTime();
            $end = $event->getEnd()->getDateTime();

            if (!$start || !$end) {
                // Full day event
                $start = $event->getStart()->getDate();
                $end = $event->getEnd()->getDate();
            }

            $blockStart = false;
            $blockEnd = false;
            foreach ($dbReservations as $i) {
                if ($i->getGCEventId() === $event->getId()) {
                    $blockStart = $i->getBlockStartDay();
                    $blockEnd = $i->getBlockEndDay();
                    break;
                }
            }

            $res[] = [
                'id' => $event->getId(),
                'start' => $start,
                'end' => $end,
                'status' => APMBSReservation::ACCEPTED,
                'blockStartDay' => $blockStart,
                'blockEndDay' => $blockEnd,
            ];
        }

        return $res;
    }

    public function updateReservation(APMBSReservation $reservation) {

        $service = $this->service;
        $event = $this->reservationToGoogleEvent($reservation);

        // If google calendar event, update, otherwise insert new event in calendar
        if ($reservation->getGCEventId()) {
            $result = $service->events->update(
                $reservation->getCabane()->getCalendarId(),
                $reservation->getGCEventId(),
                $event);
            return $result->getId();
        } else {
            $result = $service->events->insert(
                $reservation->getCabane()->getCalendarId(),
                $event);
            $reservation->setGCEventId($result->getId());
            $this->em->persist($reservation);
            $this->em->flush();

            return $result->getId();
        }
    }

    /**
     * The reservation's event as Google Calendar has it now. Null when the reservation has no event, or
     * its event was deleted in Google Calendar.
     */
    public function getReservationEvent(APMBSReservation $reservation): ?Event {
        if (!$reservation->getGCEventId()) {
            return null;
        }

        try {
            $event = $this->service->events->get(
                $reservation->getCabane()->getCalendarId(),
                $reservation->getGCEventId()
            );
        } catch (\Google\Service\Exception $e) {
            if (in_array($e->getCode(), [404, 410], true)) {
                return null;
            }

            throw $e;
        }

        // For a while after its deletion Google still returns the event, flagged as cancelled
        return $event->getStatus() === 'cancelled' ? null : $event;
    }

    /**
     * Sets the start and end of the reservation's event from the reservation. Unlike updateReservation(),
     * whatever else the event holds (title, description, colour) stays as it is in Google Calendar.
     */
    public function updateReservationDates(APMBSReservation $reservation): void {
        $event = new \Google\Service\Calendar\Event();
        $event->setStart($this->eventDateTime($reservation->getStartInstant()));
        $event->setEnd($this->eventDateTime($reservation->getEndInstant()));

        $this->service->events->patch(
            $reservation->getCabane()->getCalendarId(),
            $reservation->getGCEventId(),
            $event
        );
    }

    public function deleteReservation(APMBSReservation $reservation) {
        if (!$reservation->getGCEventId()) {
            return;
        }
        
        try {
            $service = $this->service;
            $service->events->delete(
                $reservation->getCabane()->getCalendarId(),
                $reservation->getGCEventId()
            );
        } catch (\Exception $e) {
            $this->logger->error('APMBS: failed to delete Google Calendar event', [
                'reservation' => $reservation->getId(),
                'exception'   => $e,
            ]);
        }

        $reservation->setGCEventId(null);
        $this->em->persist($reservation);
        $this->em->flush();
    }

    private function reservationToGoogleEvent(APMBSReservation $reservation) {

        $event = new \Google\Service\Calendar\Event();

        $organiser = new \Google\Service\Calendar\EventOrganizer();
        $organiser->setEmail($reservation->getEmail());
        $organiser->setDisplayName($reservation->getPrenom() . " " . $reservation->getNom());
        $event->setOrganizer($organiser);
        $event->setSummary($reservation->getTitle());

        $event->setDescription("Téléphone: " . $reservation->getPhone());

        $event->setStart($this->eventDateTime($reservation->getStartInstant()));
        $event->setEnd($this->eventDateTime($reservation->getEndInstant()));

        if ($reservation->getStatus() === APMBSReservation::PENDING) {
            $event->setColorId("5");
        } else {
            $event->setColorId("1");
        }

        // $event->setLocation($reservation->getCabane()->getLocation());
        return $event;
    }

    private function eventDateTime(\DateTimeInterface $instant) {
        $dateTime = new \Google\Service\Calendar\EventDateTime();
        $dateTime->setDateTime($instant->format(\DateTimeInterface::RFC3339));

        return $dateTime;
    }
}