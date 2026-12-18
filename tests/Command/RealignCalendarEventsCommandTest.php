<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Service\GoogleCalendarManager;
use App\Tests\Support\ServerTimezoneTrait;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Validated reservations were written to Google Calendar with the time at the cabane labelled as UTC:
 * an 08:00 reservation sits at 10:00 in summer, 09:00 in winter. The command moves those events back,
 * and must not touch an event that is anywhere else.
 */
final class RealignCalendarEventsCommandTest extends KernelTestCase
{
    use ServerTimezoneTrait;

    private EntityManagerInterface $em;
    private Cabane $cabane;

    /** @var array<string, Event|\Throwable|null> what Google Calendar holds, by event id */
    private array $googleEvents = [];

    /** @var string[] ids of the events whose dates were rewritten */
    private array $moved = [];

    protected function setUp(): void
    {
        $this->setServerTimezone('UTC');
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $this->cabane = new Cabane();
        $this->cabane->setNom('Cabane des tests');
        $this->cabane->setFromEmail('cabane@example.test');
        $this->cabane->setCalendarId('cabane-calendar@example.test');
        $this->cabane->setAvailabilityRule('[]');
        $this->em->persist($this->cabane);

        $calendar = $this->createMock(GoogleCalendarManager::class);
        $calendar->method('getReservationEvent')->willReturnCallback(function (APMBSReservation $reservation): ?Event {
            $event = $this->googleEvents[$reservation->getGCEventId()] ?? null;
            if ($event instanceof \Throwable) {
                throw $event;
            }

            return $event;
        });
        $calendar->method('updateReservationDates')->willReturnCallback(function (APMBSReservation $reservation): void {
            $this->moved[] = $reservation->getGCEventId();
        });
        static::getContainer()->set(GoogleCalendarManager::class, $calendar);
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    public function test_moves_only_the_events_sitting_at_the_late_time(): void
    {
        $this->reservation('late-summer', '2027-05-22 08:00:00', '2027-05-22 18:00:00');
        $this->inGoogle('late-summer', '2027-05-22T10:00:00+02:00', '2027-05-22T20:00:00+02:00');

        $this->reservation('late-winter', '2027-01-16 08:00:00', '2027-01-17 18:00:00');
        $this->inGoogle('late-winter', '2027-01-16T09:00:00+01:00', '2027-01-17T19:00:00+01:00');

        $this->reservation('already-right', '2027-06-05 08:00:00', '2027-06-05 18:00:00');
        $this->inGoogle('already-right', '2027-06-05T08:00:00+02:00', '2027-06-05T18:00:00+02:00');

        $this->reservation('moved-by-hand', '2027-06-12 08:00:00', '2027-06-12 18:00:00');
        $this->inGoogle('moved-by-hand', '2027-06-12T09:30:00+02:00', '2027-06-12T18:00:00+02:00');

        $this->reservation('made-all-day', '2027-06-19 08:00:00', '2027-06-19 18:00:00');
        $this->googleEvents['made-all-day'] = $this->event($this->allDay('2027-06-19'), $this->allDay('2027-06-20'));

        $this->reservation('deleted-in-google', '2027-06-26 08:00:00', '2027-06-26 18:00:00');
        $this->googleEvents['deleted-in-google'] = null;

        $this->reservation(null, '2027-07-03 08:00:00', '2027-07-03 18:00:00'); // pending: never sent to Google
        $this->em->flush();

        $tester = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['late-winter', 'late-summer'], $this->moved);

        $output = $tester->getDisplay();
        $this->assertStringContainsString('2 event(s) moved, 1 already at the right time, 3 left as is.', $output);
        // What was not moved is shown with where Google Calendar has it, so it can be checked by hand
        $this->assertStringContainsString('12.06.2027 09:30 - 12.06.2027 18:00', $output);
        $this->assertStringContainsString('2027-06-19 (all day)', $output);
    }

    public function test_dry_run_changes_nothing_in_google_calendar(): void
    {
        $this->reservation('late-summer', '2027-05-22 08:00:00', '2027-05-22 18:00:00');
        $this->inGoogle('late-summer', '2027-05-22T10:00:00+02:00', '2027-05-22T20:00:00+02:00');
        $this->em->flush();

        $tester = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame([], $this->moved);
        $this->assertStringContainsString('would be moved', $tester->getDisplay());
        $this->assertStringContainsString('1 event(s) to move', $tester->getDisplay());
    }

    public function test_an_event_google_refuses_to_return_fails_the_command_without_stopping_it(): void
    {
        $this->reservation('unreachable', '2027-05-15 08:00:00', '2027-05-15 18:00:00');
        $this->googleEvents['unreachable'] = new \RuntimeException('Rate Limit Exceeded');

        $this->reservation('late-summer', '2027-05-22 08:00:00', '2027-05-22 18:00:00');
        $this->inGoogle('late-summer', '2027-05-22T10:00:00+02:00', '2027-05-22T20:00:00+02:00');
        $this->em->flush();

        $tester = $this->runCommand();

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(['late-summer'], $this->moved);
        $this->assertStringContainsString('failed: Rate Limit Exceeded', $tester->getDisplay());
    }

    private function runCommand(array $options = []): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('netbs:apmbs:realign-calendar-events'));
        $tester->execute($options);

        return $tester;
    }

    private function reservation(?string $eventId, string $start, string $end): void
    {
        $reservation = new APMBSReservation();
        $reservation->setCabane($this->cabane);
        $reservation->setStatus(APMBSReservation::ACCEPTED);
        $reservation->setGCEventId($eventId);
        $reservation->setStart(new \DateTime($start));
        $reservation->setEnd(new \DateTime($end));
        $reservation->setPrenom('Camille');
        $reservation->setNom('Rochat');
        $reservation->setEmail('camille@example.test');
        $reservation->setPhone('021 000 00 00');
        $reservation->setUnite('Troupe des tests');
        $reservation->setRue('Chemin des Tests 1');
        $reservation->setNpa('1000');
        $reservation->setLocalite('Lausanne');
        $this->em->persist($reservation);
    }

    private function inGoogle(string $eventId, string $start, string $end): void
    {
        $this->googleEvents[$eventId] = $this->event($this->timed($start), $this->timed($end));
    }

    private function event(EventDateTime $start, EventDateTime $end): Event
    {
        $event = new Event();
        $event->setStart($start);
        $event->setEnd($end);

        return $event;
    }

    private function timed(string $dateTime): EventDateTime
    {
        $time = new EventDateTime();
        $time->setDateTime($dateTime);

        return $time;
    }

    private function allDay(string $date): EventDateTime
    {
        $time = new EventDateTime();
        $time->setDate($date);

        return $time;
    }
}
