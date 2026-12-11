<?php

declare(strict_types=1);

namespace App\Tests\AuthBundle\Security;

use App\Entity\BSUser;
use NetBS\AuthBundle\Security\OidcAwareLoginSuccessHandler;
use NetBS\SecureBundle\TwoFactor\TwoFactorReminder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class OidcAwareLoginSuccessHandlerTest extends TestCase
{
    private function login(bool $remind, array $query = []): array
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(
            fn(string $route, array $params = []) => '/' . $route . ($params ? '?' . http_build_query($params) : ''),
        );
        $reminder = $this->createConfiguredMock(TwoFactorReminder::class, ['applies' => $remind]);

        $request = new Request($query);
        $request->setSession($session = new Session(new MockArraySessionStorage()));

        $user  = new BSUser();
        $token = new UsernamePasswordToken($user, 'netbs', []);

        $response = (new OidcAwareLoginSuccessHandler($router, $reminder, 'dashboard'))->onAuthenticationSuccess($request, $token);

        return [$response->headers->get('Location'), $session->get(TwoFactorReminder::TARGET_KEY)];
    }

    public function test_reminded_user_sees_reminder_then_keeps_the_oidc_destination(): void
    {
        [$location, $target] = $this->login(true, ['login_challenge' => 'abc']);

        $this->assertSame('/' . TwoFactorReminder::ROUTE, $location);
        $this->assertSame('/oidc_login?login_challenge=abc', $target);
    }

    public function test_other_users_go_straight_on(): void
    {
        [$location, $target] = $this->login(false);

        $this->assertSame('/dashboard', $location);
        $this->assertNull($target);
    }
}
