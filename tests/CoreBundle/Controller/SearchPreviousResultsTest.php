<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\Controller;

use App\Entity\BSMembre;
use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\FichierBundle\Entity\Famille;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** "Fusionner avec les résultats précédents" sends the earlier ids back through a hidden field. */
final class SearchPreviousResultsTest extends WebTestCase
{
    use UserFactoryTrait;

    private const NOM = 'SearchPreviousTest';

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em     = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $this->cleanUp();
        $this->client->loginUser($this->persistUser($this->client, 'search-previous', roles: ['ROLE_USER', 'ROLE_READ_EVERYWHERE']), 'netbs');
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        $db = $this->em->getConnection();
        $db->executeStatement("DELETE l FROM netbs_core_audit_log l JOIN sauvabelin_netbs_users u ON u.id = l.user_id WHERE u.username = 'search-previous'");
        $db->executeStatement("DELETE FROM sauvabelin_netbs_users WHERE username = 'search-previous'");
        $db->executeStatement("DELETE m FROM sauvabelin_netbs_membres m JOIN netbs_fichier_familles f ON f.id = m.famille_id WHERE f.nom = '" . self::NOM . "'");
        $db->executeStatement("DELETE FROM netbs_fichier_familles WHERE nom = '" . self::NOM . "'");
    }

    /** @return string the hidden field of the page that comes back */
    private function search(string $previousResults, string $prenom): string
    {
        $crawler = $this->client->request('GET', '/netBS/fichier/membre/search');
        $form    = $crawler->filter('form[data-skip-validation]')->form();
        $field   = array_values(array_filter(array_keys($form->all()), fn(string $name) => str_ends_with($name, '[prenom]')))[0];

        $values = $form->getPhpValues();
        parse_str(http_build_query([$field => $prenom]), $search);
        $crawler = $this->client->request('POST', '/netBS/fichier/membre/search', array_replace_recursive($values, $search, [
            'previous_results'    => $previousResults,
            'merge_with_previous' => '1',
        ]));
        $this->assertResponseIsSuccessful();

        return $crawler->filter('input[name=previous_results]')->attr('value');
    }

    public function test_earlier_results_are_merged_with_the_new_ones(): void
    {
        $famille = new Famille();
        $famille->setNom(self::NOM);
        foreach (['Previousalice', 'Previousbob'] as $prenom) {
            $membre = new BSMembre();
            $membre->setPrenom($prenom);
            $membre->setSexe('femme');
            $membre->setStatut(BSMembre::INSCRIT);
            $membre->setNaissance(new \DateTime('2000-01-01'));
            $membre->setInscription(new \DateTime('2020-01-01'));
            $famille->addMembre($membre);
        }
        $this->em->persist($famille);
        $this->em->flush();
        [$alice, $bob] = $famille->getMembres()->map(fn(BSMembre $m) => $m->getId())->toArray();

        $first = $this->search('[]', 'Previousalice');
        $this->assertSame([$alice], json_decode($first));

        $this->assertEqualsCanonicalizing([$alice, $bob], json_decode($this->search($first, 'Previousbob')));
        $page = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Previousalice', $page);
        $this->assertStringContainsString('Previousbob', $page);
    }

    /** @dataProvider forgedValues */
    public function test_a_forged_field_is_ignored(string $value): void
    {
        $this->assertSame('[]', $this->search($value, 'no-such-membre'));
    }

    public static function forgedValues(): array
    {
        return [
            'PHP object'    => ['O:8:"DateTime":0:{}'],
            'not a list'    => ['5'],
            'nested values' => ['[["a"],{"b":1},"c"]'],
            'empty'         => [''],
        ];
    }
}
