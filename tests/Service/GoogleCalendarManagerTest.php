<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Service\GoogleCalendarManager;
use App\Tests\Support\ServerTimezoneTrait;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Exception as GoogleServiceException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\MailerInterface;

/**
 * Google Calendar stores points in time. A reservation written with the server's UTC offset instead
 * of the cabane's sat two hours late in the calendar in summer, one hour late in winter.
 */
final class GoogleCalendarManagerTest extends TestCase
{
    use ServerTimezoneTrait;

    protected function setUp(): void
    {
        $this->setServerTimezone('UTC');
    }

    public function test_validated_reservation_is_written_at_its_own_times(): void
    {
        $events = new class {
            /** @var Event[] */
            public array $inserted = [];

            public function insert(string $calendarId, Event $event): Event
            {
                $this->inserted[] = $event;
                $event->setId('new-event');

                return $event;
            }
        };
        $reservation = $this->reservation('2027-05-22 08:00:00', '2027-05-22 18:00:00', eventId: null);

        $this->managerTalkingTo($events)->updateReservation($reservation);

        $this->assertCount(1, $events->inserted);
        $this->assertSame('2027-05-22T08:00:00+02:00', $events->inserted[0]->getStart()->getDateTime());
        $this->assertSame('2027-05-22T18:00:00+02:00', $events->inserted[0]->getEnd()->getDateTime());
        $this->assertSame('new-event', $reservation->getGCEventId());
    }

    public function test_updating_dates_sends_only_the_start_and_end(): void
    {
        $events = new class {
            /** @var array<int, array{string, string, Event}> */
            public array $patched = [];

            public function patch(string $calendarId, string $eventId, Event $event): Event
            {
                $this->patched[] = [$calendarId, $eventId, $event];

                return $event;
            }
        };
        $reservation = $this->reservation('2027-01-16 08:00:00', '2027-01-16 18:00:00', eventId: 'existing-event');

        $this->managerTalkingTo($events)->updateReservationDates($reservation);

        $this->assertCount(1, $events->patched);
        [$calendarId, $eventId, $event] = $events->patched[0];
        $this->assertSame('cabane-calendar@example.test', $calendarId);
        $this->assertSame('existing-event', $eventId);
        // A patch only changes the fields it carries: the title and description stay as they are in Google
        $this->assertEquals(
            (object) [
                'start' => (object) ['dateTime' => '2027-01-16T08:00:00+01:00'],
                'end'   => (object) ['dateTime' => '2027-01-16T18:00:00+01:00'],
            ],
            $event->toSimpleObject(),
        );
    }

    public function test_reservation_event_is_null_once_deleted_in_google_calendar(): void
    {
        $reservation = $this->reservation('2027-05-22 08:00:00', '2027-05-22 18:00:00', eventId: 'existing-event');

        $gone = new class {
            public function get(string $calendarId, string $eventId): Event
            {
                throw new GoogleServiceException('Resource has been deleted', 410);
            }
        };
        $this->assertNull($this->managerTalkingTo($gone)->getReservationEvent($reservation));

        // For a while after its deletion Google still returns the event, flagged as cancelled
        $cancelled = new class {
            public function get(string $calendarId, string $eventId): Event
            {
                $event = new Event();
                $event->setStatus('cancelled');

                return $event;
            }
        };
        $this->assertNull($this->managerTalkingTo($cancelled)->getReservationEvent($reservation));
    }

    public function test_reservation_event_is_returned_as_google_calendar_has_it(): void
    {
        $reservation = $this->reservation('2027-05-22 08:00:00', '2027-05-22 18:00:00', eventId: 'existing-event');
        $events = new class {
            public function get(string $calendarId, string $eventId): Event
            {
                $start = new EventDateTime();
                $start->setDateTime('2027-05-22T10:00:00+02:00');
                $event = new Event();
                $event->setId($eventId);
                $event->setStatus('confirmed');
                $event->setStart($start);

                return $event;
            }
        };

        $event = $this->managerTalkingTo($events)->getReservationEvent($reservation);

        $this->assertSame('existing-event', $event->getId());
        $this->assertSame('2027-05-22T10:00:00+02:00', $event->getStart()->getDateTime());
    }

    public function test_other_google_errors_are_not_mistaken_for_a_deleted_event(): void
    {
        $reservation = $this->reservation('2027-05-22 08:00:00', '2027-05-22 18:00:00', eventId: 'existing-event');
        $events = new class {
            public function get(string $calendarId, string $eventId): Event
            {
                throw new GoogleServiceException('Rate Limit Exceeded', 403);
            }
        };

        $this->expectException(GoogleServiceException::class);
        $this->managerTalkingTo($events)->getReservationEvent($reservation);
    }

    /**
     * The manager builds its Google client itself, so the events endpoint is swapped for a double
     * after construction: nothing here reaches Google.
     */
    private function managerTalkingTo(object $events): GoogleCalendarManager
    {
        $manager = new GoogleCalendarManager(
            ['type' => 'service_account', 'client_id' => 'test', 'client_email' => 'test@example.test', 'private_key' => 'test'],
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(MailerInterface::class),
            new NullLogger(),
        );
        (new \ReflectionProperty(GoogleCalendarManager::class, 'service'))->setValue($manager, (object) ['events' => $events]);

        return $manager;
    }

    private function reservation(string $start, string $end, ?string $eventId): APMBSReservation
    {
        $cabane = new Cabane();
        $cabane->setNom('Cabane des tests');
        $cabane->setCalendarId('cabane-calendar@example.test');

        $reservation = new APMBSReservation();
        $reservation->setCabane($cabane);
        $reservation->setStart(new \DateTime($start));
        $reservation->setEnd(new \DateTime($end));
        $reservation->setPrenom('Camille');
        $reservation->setNom('Rochat');
        $reservation->setEmail('camille@example.test');
        $reservation->setPhone('021 000 00 00');
        $reservation->setUnite('Troupe des tests');
        $reservation->setGCEventId($eventId);

        return $reservation;
    }
}
