<?php

declare(strict_types=1);

namespace App\Tests\FacturationBundle;

use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Ovesco\FacturationBundle\Entity\Compte;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** A value that another bank account already has is explained on its field; it was a raw SQL error. */
final class CompteDuplicateTest extends WebTestCase
{
    use UserFactoryTrait;

    private const EXISTING = ['nom' => 'compte-test A', 'iban' => 'TEST-IBAN-A', 'qrIban' => 'TEST-QR-A', 'ccp' => 'TEST-CCP-A'];
    private const OTHER    = ['nom' => 'compte-test B', 'iban' => 'TEST-IBAN-B', 'qrIban' => 'TEST-QR-B', 'ccp' => 'TEST-CCP-B'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // keeps the transaction open between requests
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $this->persistCompte(self::EXISTING);
        $this->client->loginUser($this->persistUser($this->client, 'compte-tresorier', roles: ['ROLE_USER', 'ROLE_TRESORIER']), 'netbs');
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    /** @param array<string, string> $values */
    private function persistCompte(array $values): Compte
    {
        $compte = new Compte();
        foreach ($values as $field => $value) {
            $compte->{'set' . ucfirst($field)}($value);
        }
        $this->em->persist($compte);
        $this->em->flush();

        return $compte;
    }

    private function comptes(): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM ovesco_facturation_comptes WHERE nom LIKE 'compte-test%'");
    }

    /** @return iterable<string, array{string, string}> */
    public static function uniqueFields(): iterable
    {
        yield 'name' => ['nom', 'Un compte porte déjà ce nom.'];
        yield 'IBAN' => ['iban', 'Un compte a déjà cet IBAN.'];
        yield 'QR-IBAN' => ['qrIban', 'Un compte a déjà ce QR-IBAN.'];
        yield 'CCP' => ['ccp', 'Un compte a déjà ce CCP.'];
    }

    /** @dataProvider uniqueFields */
    public function test_the_form_stays_open_with_what_was_typed(string $field, string $message): void
    {
        $form = $this->client->request('GET', '/netBS/facturation/compte/modal/add')->filter('form')->form();
        foreach ([$field => self::EXISTING[$field]] + self::OTHER as $name => $value) {
            $form["compte[$name]"] = $value;
        }
        $page = $this->client->submit($form);

        $this->assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString($message, $page->filter('form')->text());
        $this->assertStringNotContainsString('SQLSTATE', $this->client->getResponse()->getContent());
        foreach ([$field => self::EXISTING[$field]] + self::OTHER as $name => $value) {
            $this->assertSame($value, $page->filter("[name='compte[$name]']")->attr('value'));
        }
        $this->assertSame(1, $this->comptes());
    }

    public function test_other_values_are_saved(): void
    {
        $form = $this->client->request('GET', '/netBS/facturation/compte/modal/add')->filter('form')->form();
        foreach (self::OTHER as $name => $value) {
            $form["compte[$name]"] = $value;
        }
        $this->client->submit($form);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame(2, $this->comptes());
    }

    /** @dataProvider uniqueFields */
    public function test_inline_editing_says_it_too(string $field, string $message): void
    {
        $this->client->request('POST', '/netBS/utils/xeditable', [
            'pk'    => $this->persistCompte(self::OTHER)->getId(),
            'name'  => json_encode(['field' => $field, 'type' => 'text', 'multiple' => 'false', 'itemClass' => base64_encode(Compte::class)]),
            'value' => self::EXISTING[$field],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(['message' => $message], json_decode($this->client->getResponse()->getContent(), true));
    }
}
