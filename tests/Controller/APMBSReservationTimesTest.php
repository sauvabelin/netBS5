<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Service\GoogleCalendarManager;
use App\Tests\Support\ServerTimezoneTrait;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A reservation holds the time on the clock at the cabane (Swiss time), stored without timezone.
 * The server runs in UTC, and every place that let PHP attach or convert a timezone showed another
 * time: a reservation from 08h00 to 18h00 was confirmed by email as 06h00 to 16h00 and drawn in the
 * back-office calendar from 10:00 to 20:00, while its own page said 08h00 to 18h00.
 */
final class APMBSReservationTimesTest extends WebTestCase
{
    use ServerTimezoneTrait;
    use UserFactoryTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Cabane $cabane;

    protected function setUp(): void
    {
        $this->setServerTimezone('UTC');

        $this->client = static::createClient();
        $this->em     = static::getContainer()->get(EntityManagerInterface::class);
        // Each test makes a single request, so the kernel (and this transaction) lives until tearDown
        $this->em->getConnection()->beginTransaction();

        $this->cabane = new Cabane();
        $this->cabane->setNom('Cabane des tests');
        $this->cabane->setFromEmail('cabane@example.test');
        $this->cabane->setCalendarId('cabane-calendar@example.test');
        $this->cabane->setAvailabilityRule('[]');
        $this->em->persist($this->cabane);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    /**
     * What the website sends for 08:00 to 18:00 picked in its calendar: local time followed by the
     * UTC offset of the visitor's device on that day.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function pickedDays(): iterable
    {
        yield 'summer time' => ['2027-05-22', '+02:00'];
        yield 'winter time' => ['2027-01-16', '+01:00'];
        yield 'visitor whose device is on another timezone' => ['2027-05-22', '-05:00'];
    }

    /** @dataProvider pickedDays */
    public function test_confirmation_email_and_database_hold_the_times_picked_on_the_website(string $day, string $offset): void
    {
        $this->client->request(
            'POST',
            '/api/v1/public/netBS/apmbs/cabane-reservation/' . $this->cabane->getId(),
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'start'       => "{$day}T08:00:00.000{$offset}",
                'end'         => "{$day}T18:00:00.000{$offset}",
                'firstname'   => 'Camille',
                'lastname'    => 'Rochat',
                'email'       => 'camille@example.test',
                'phone'       => '021 000 00 00',
                'unit'        => 'Troupe des tests',
                'street'      => 'Chemin des Tests 1',
                'npa'         => '1000',
                'city'        => 'Lausanne',
                'description' => 'Week-end de troupe',
            ]),
        );

        $this->assertResponseIsSuccessful();

        $shownDay = (new \DateTimeImmutable($day))->format('d.m.Y');
        $this->assertEmailCount(2); // the visitor's confirmation, then its copy to the cabane's address
        foreach ([0, 1] as $index) {
            $email = $this->getMailerMessage($index);
            $this->assertEmailHtmlBodyContains($email, "$shownDay 08h00");
            $this->assertEmailHtmlBodyContains($email, "$shownDay 18h00");
        }

        $this->assertSame(
            ['start' => "$day 08:00:00", 'end' => "$day 18:00:00"],
            $this->em->getConnection()->fetchAssociative(
                'SELECT `start`, `end` FROM sauvabelin_apmbs_reservations WHERE cabane_id = ?',
                [$this->cabane->getId()],
            ),
        );
    }

    public function test_back_office_calendar_draws_a_reservation_at_its_own_times(): void
    {
        $this->persistReservation('2027-05-22 08:00:00', '2027-05-22 18:00:00');
        $this->replaceGoogleCalendar()->method('listReservations')->willReturn([]);
        $this->loginAsIntendant();

        $this->client->request(
            'GET',
            sprintf('/netBS/bs/apmbs/cabane/%d/full-calendar-reservations', $this->cabane->getId()),
            ['start' => '2027-05-17T00:00:00+02:00', 'end' => '2027-05-24T00:00:00+02:00'],
        );

        $this->assertResponseIsSuccessful();
        $events = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertCount(1, $events);
        // FullCalendar converts to the browser's timezone: only the right offset gives 08:00 on screen
        $this->assertSame('2027-05-22T08:00:00+02:00', $events[0]['start']);
        $this->assertSame('2027-05-22T18:00:00+02:00', $events[0]['end']);
    }

    public function test_reservation_page_looks_for_conflicts_over_the_reservation_own_times(): void
    {
        $reservation = $this->persistReservation('2027-05-22 08:00:00', '2027-05-22 18:00:00');
        $this->replaceGoogleCalendar()->expects($this->once())->method('listReservations')->with(
            $this->anything(),
            $this->equalTo(new \DateTimeImmutable('2027-05-22T08:00:00+02:00')),
            $this->equalTo(new \DateTimeImmutable('2027-05-22T18:00:00+02:00')),
        )->willReturn([]);
        $this->loginAsIntendant();

        $this->client->request('GET', '/netBS/bs/apmbs/reservation/' . $reservation->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', '22.05.2027 08h00');
    }

    public function test_reservation_page_opens_its_calendar_on_the_reservation_start(): void
    {
        // A Sunday, late: two hours off, the calendar would open on the following week
        $reservation = $this->persistReservation('2027-05-23 23:00:00', '2027-05-24 10:00:00');
        $this->replaceGoogleCalendar()->method('listReservations')->willReturn([]);
        $this->loginAsIntendant();

        $crawler = $this->client->request('GET', '/netBS/bs/apmbs/reservation/' . $reservation->getId());

        $this->assertResponseIsSuccessful();
        $this->assertEquals(
            new \DateTimeImmutable('2027-05-23T23:00:00+02:00'),
            new \DateTimeImmutable($crawler->filter('#calendar')->attr('data-calendar-initial-date-value')),
        );
    }

    private function persistReservation(string $start, string $end): APMBSReservation
    {
        $reservation = new APMBSReservation();
        $reservation->setCabane($this->cabane);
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
        $this->em->flush();

        return $reservation;
    }

    /** Google Calendar is never called for real: the back office gets a double in its place. */
    private function replaceGoogleCalendar(): GoogleCalendarManager&MockObject
    {
        $calendar = $this->createMock(GoogleCalendarManager::class);
        static::getContainer()->set(GoogleCalendarManager::class, $calendar);

        return $calendar;
    }

    private function loginAsIntendant(): void
    {
        $user = $this->persistUser($this->client, 'apmbs-times-intendant', roles: ['ROLE_USER', 'ROLE_APMBS']);
        $this->client->loginUser($user, 'netbs');
    }
}
