<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\Service;

use NetBS\CoreBundle\Service\History;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;

/** Where a deletion sends the user back to. */
final class HistoryTest extends TestCase
{
    private Session $session;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
    }

    /** @param array<string, string> $headers */
    private function open(string $route, array $headers = []): History
    {
        $request = Request::create('https://netbs.test/' . $route);
        $request->attributes->add(['_route' => $route, '_route_params' => []]);
        $request->headers->add($headers);
        $request->setSession($this->session);
        $stack = new RequestStack();
        $stack->push($request);
        $router = $this->createStub(RouterInterface::class);
        $router->method('generate')->willReturnCallback(fn (string $name) => '/' . $name);

        // One instance per request, as in the application.
        $history = new History($stack, $router);
        $history->update();

        return $history;
    }

    public function test_a_page_loaded_on_hover_is_not_a_visit(): void
    {
        $this->open('home');
        $this->open('members');
        $this->open('hovered', ['X-Sec-Purpose' => 'prefetch']);

        $this->assertSame('/members', $this->open('delete')->getPreviousRoute()->getTargetUrl());
    }

    /** Turbo shows a page loaded on hover without asking for it again, so the history misses it. */
    public function test_it_returns_to_the_page_the_action_was_launched_from(): void
    {
        $this->open('home');
        $this->open('members');
        $this->open('groups', ['X-Sec-Purpose' => 'prefetch']);

        $history = $this->open('delete', ['Referer' => 'https://netbs.test/groups?page=2']);

        $this->assertSame('https://netbs.test/groups?page=2', $history->getPreviousRoute()->getTargetUrl());
    }

    /**
     * @testWith ["https://elsewhere.test/members"]
     *           ["https://netbs.test.elsewhere.test/members"]
     */
    public function test_it_never_returns_to_another_site(string $referer): void
    {
        $this->open('home');
        $this->open('members');

        $this->assertSame('/members', $this->open('delete', ['Referer' => $referer])->getPreviousRoute()->getTargetUrl());
    }
}
