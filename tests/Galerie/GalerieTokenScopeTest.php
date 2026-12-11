<?php

declare(strict_types=1);

namespace App\Tests\Galerie;

use App\Model\GalerieConfig;
use App\Tests\Support\UserFactoryTrait;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * API tokens exist for the Galerie app only: they open the galerie routes and
 * nothing else under /api/v1/netBS, and a token not minted as a Galerie token
 * is refused.
 */
final class GalerieTokenScopeTest extends WebTestCase
{
    use UserFactoryTrait;

    private const PASSWORD = 'C0rrect-horse-battery';
    private const DIRECTORY = '/api/v1/netBS/galerie/directory';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        // The directory endpoint lists the galerie root, absent on a fresh checkout (CI).
        $root = static::getContainer()->get(GalerieConfig::class)->getFullMappedDirectory();
        if (!is_dir($root)) {
            mkdir($root, 0777, true);
        }
    }

    public function test_galerie_token_works_only_on_galerie_routes(): void
    {
        $this->persistUser($this->client, 'galerie-token-user', null, self::PASSWORD, ['ROLE_USER']);

        $this->client->request('POST', '/api/v1/netBS/gettoken', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['username' => 'galerie-token-user', 'password' => self::PASSWORD]));
        $this->assertResponseIsSuccessful();
        $token = json_decode($this->client->getResponse()->getContent(), true)['token'];

        $this->client->request('GET', self::DIRECTORY, server: ['HTTP_X_AUTHORIZATION' => "Bearer $token"]);
        $this->assertResponseStatusCodeSame(200);

        // test-only route (config/routes/test_probe.yaml): reaches access_control
        $this->client->request('GET', '/api/v1/netBS/test-probe', server: ['HTTP_X_AUTHORIZATION' => "Bearer $token"]);
        $this->assertContains($this->client->getResponse()->getStatusCode(), [401, 403]);
    }

    public function test_unscoped_token_rejected(): void
    {
        $this->persistUser($this->client, 'galerie-unscoped-user', null, self::PASSWORD, ['ROLE_USER']);

        $token = static::getContainer()->get(JWTEncoderInterface::class)
            ->encode(['username' => 'galerie-unscoped-user', 'exp' => time() + 600]);

        $this->client->request('GET', self::DIRECTORY, server: ['HTTP_X_AUTHORIZATION' => "Bearer $token"]);
        $this->assertResponseStatusCodeSame(401);
    }
}
