<?php

namespace NetBS\CoreBundle\EventListener;

use Doctrine\DBAL\Exception\DriverException;
use NetBS\CoreBundle\Utils\ConstraintMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Safety net for uncaught DB constraint violations (SQLSTATE 23xxx). Returns
 * 422 — never redirects, so the browser keeps the user's form data in history.
 * Controllers should prefer HandlesFormPersistenceTrait for forms they own.
 */
class DatabaseExceptionListener
{
    private RequestStack $requestStack;
    private LoggerInterface $logger;

    public function __construct(RequestStack $requestStack, LoggerInterface $logger)
    {
        $this->requestStack = $requestStack;
        $this->logger = $logger;
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $dbException = $this->findDriverExceptionInChain($event->getThrowable());

        if (!$dbException || !$this->isConstraintViolation($dbException)) {
            return;
        }

        // Answering here keeps Symfony's own listener from logging the exception.
        $this->logger->error('Database constraint violation: ' . $dbException->getMessage(), ['exception' => $event->getThrowable()]);

        $message = ConstraintMessage::for($dbException);
        $this->requestStack->getSession()->getFlashBag()->add('error', $message . " Si le problème persiste, contactez un administrateur.");

        // 422 so Turbo re-renders the response body in place instead of navigating.
        $event->setResponse(new Response(
            $this->renderErrorBody($message),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            ['Content-Type' => 'text/html; charset=utf-8'],
        ));
    }

    private function findDriverExceptionInChain(?\Throwable $exception): ?DriverException
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DriverException) {
                return $current;
            }
        }
        return null;
    }

    private function isConstraintViolation(DriverException $exception): bool
    {
        $sqlState = $exception->getSQLState();
        return $sqlState !== null && str_starts_with($sqlState, '23');
    }

    private function renderErrorBody(string $message): string
    {
        $escaped = htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return <<<HTML
            <!doctype html>
            <html lang="fr">
            <head><meta charset="utf-8"><title>Enregistrement impossible</title></head>
            <body>
                <h1>Enregistrement impossible</h1>
                <p>{$escaped}</p>
                <p>Cliquez sur le bouton « précédent » de votre navigateur pour
                   retrouver le formulaire et corriger les valeurs.</p>
            </body>
            </html>
            HTML;
    }
}
