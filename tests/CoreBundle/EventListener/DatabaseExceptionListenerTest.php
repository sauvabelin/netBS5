<?php

declare(strict_types=1);

namespace App\Tests\CoreBundle\EventListener;

use App\Tests\Support\CollectingLogger;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Controller\Trait\HandlesFormPersistenceTrait;
use NetBS\CoreBundle\EventListener\DatabaseExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** A value refused by the database: a clear message on the page, the SQL detail only in the log. */
final class DatabaseExceptionListenerTest extends TestCase
{
    private const SQL = "SQLSTATE[23000]: Duplicate entry 'Camille' for key 'UNIQ_1234'";

    private CollectingLogger $logger;
    private Session $session;

    protected function setUp(): void
    {
        $this->logger  = new CollectingLogger();
        $this->session = new Session(new MockArraySessionStorage());
    }

    /** @param class-string<DriverException> $class */
    private function refusal(string $class, string $sqlState = '23000'): DriverException
    {
        return new $class(new class(self::SQL, $sqlState, 1062) extends AbstractException {}, null);
    }

    private function handle(\Throwable $exception): ExceptionEvent
    {
        $request = new Request();
        $request->setSession($this->session);
        $stack = new RequestStack();
        $stack->push($request);
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $exception);
        (new DatabaseExceptionListener($stack, $this->logger))->onKernelException($event);

        return $event;
    }

    /** @return iterable<string, array{class-string<DriverException>, string}> */
    public static function refusals(): iterable
    {
        yield 'duplicate' => [UniqueConstraintViolationException::class, 'existe déjà'];
        yield 'missing' => [NotNullConstraintViolationException::class, 'obligatoire'];
        yield 'still used' => [ForeignKeyConstraintViolationException::class, 'encore utilisé ailleurs'];
        yield 'other' => [DriverException::class, "a refusé l'enregistrement"];
    }

    /**
     * @dataProvider refusals
     *
     * @param class-string<DriverException> $class
     */
    public function test_the_page_explains_and_the_log_has_the_detail(string $class, string $message): void
    {
        $exception = new \RuntimeException('wrapped', 0, $this->refusal($class));

        $response = $this->handle($exception)->getResponse();

        $this->assertSame(422, $response->getStatusCode());
        $shown = html_entity_decode($response->getContent(), ENT_QUOTES | ENT_HTML5) . implode($this->session->getFlashBag()->get('error'));
        $this->assertSame(2, substr_count($shown, $message), $shown);
        foreach (['SQLSTATE', 'Camille', 'UNIQ_'] as $detail) {
            $this->assertStringNotContainsString($detail, $shown);
        }
        $this->assertSame(1, $this->logger->count('error'));
        $this->assertStringContainsString(self::SQL, $this->logger->records[0]['message']);
        $this->assertSame($exception, $this->logger->records[0]['context']['exception']);
    }

    public function test_other_errors_are_left_alone(): void
    {
        $this->assertNull($this->handle(new \RuntimeException('something else'))->getResponse());
        $this->assertNull($this->handle($this->refusal(DriverException::class, '42S02'))->getResponse());
        $this->assertSame([], $this->logger->records);
    }

    public function test_a_form_shows_the_same_message(): void
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('flush')->willThrowException($this->refusal(UniqueConstraintViolationException::class));
        $form = Forms::createFormFactory()->createBuilder()->getForm();
        $controller = new class {
            use HandlesFormPersistenceTrait { flushOrAttachConstraintError as public; }
        };

        $this->assertFalse($controller->flushOrAttachConstraintError($em, $form, $this->logger));

        $this->assertStringContainsString('existe déjà', $form->getErrors()[0]->getMessage());
        $this->assertStringNotContainsString('SQLSTATE', $form->getErrors()[0]->getMessage());
        $this->assertStringContainsString(self::SQL, $this->logger->records[0]['message']);
    }
}
