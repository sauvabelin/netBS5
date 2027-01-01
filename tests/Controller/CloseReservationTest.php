<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Service\GoogleCalendarManager;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** "Marquer comme payée" was a link: opening its address was enough to close the reservation. */
final class CloseReservationTest extends WebTestCase
{
    use UserFactoryTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $id;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // keeps the transaction open between requests
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $cabane = new Cabane();
        $cabane->setNom('Cabane des tests');
        $cabane->setFromEmail('cabane@example.test');
        $cabane->setCalendarId('cabane-calendar@example.test');
        $cabane->setAvailabilityRule('[]');
        $this->em->persist($cabane);

        $reservation = new APMBSReservation();
        $reservation->setCabane($cabane);
        $reservation->setStart(new \DateTime('2027-05-22 08:00'));
        $reservation->setEnd(new \DateTime('2027-05-22 18:00'));
        $reservation->setPrenom('Camille');
        $reservation->setNom('Rochat');
        $reservation->setEmail('camille@example.test');
        $reservation->setPhone('021 000 00 00');
        $reservation->setUnite('Troupe des tests');
        $reservation->setRue('Chemin des Tests 1');
        $reservation->setNpa('1000');
        $reservation->setLocalite('Lausanne');
        $this->em->persist($reservation);
        $user = $this->persistUser($this->client, 'close-reservation', roles: ['ROLE_USER', 'ROLE_APMBS']);
        $this->id = $reservation->getId();

        $calendar = $this->createStub(GoogleCalendarManager::class);
        $calendar->method('listReservations')->willReturn([]);
        static::getContainer()->set(GoogleCalendarManager::class, $calendar);
        $this->client->loginUser($user, 'netbs');
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function status(): string
    {
        return $this->em->getConnection()->fetchOne('SELECT status FROM sauvabelin_apmbs_reservations WHERE id = ?', [$this->id]);
    }

    public function test_opening_the_address_changes_nothing(): void
    {
        $this->client->request('GET', "/netBS/bs/apmbs/reservation/{$this->id}/close");

        $this->assertResponseStatusCodeSame(405);
        $this->assertSame(APMBSReservation::PENDING, $this->status());
    }

    public function test_a_form_of_another_site_changes_nothing(): void
    {
        $this->client->request('POST', "/netBS/bs/apmbs/reservation/{$this->id}/close");

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(APMBSReservation::PENDING, $this->status());
    }

    public function test_the_button_closes_the_reservation(): void
    {
        $crawler = $this->client->request('GET', "/netBS/bs/apmbs/reservation/{$this->id}");
        $this->assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Marquer comme payée')->form());

        $this->assertResponseRedirects("/netBS/bs/apmbs/reservation/{$this->id}");
        $this->assertSame(APMBSReservation::CLOSED, $this->status());
    }
}
