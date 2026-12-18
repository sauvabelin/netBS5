<?php

declare(strict_types=1);

namespace App\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * API tokens are for the Galerie app only: they are minted with a "galerie"
 * scope, and any token without it is refused (access_control then confines the
 * scoped ones to the galerie routes).
 */
final class GalerieTokenScopeListener
{
    public const SCOPE = 'galerie';

    #[AsEventListener(event: 'lexik_jwt_authentication.on_jwt_created')]
    public function onJwtCreated(JWTCreatedEvent $e): void
    {
        $e->setData($e->getData() + ['scope' => self::SCOPE]);
    }

    #[AsEventListener(event: 'lexik_jwt_authentication.on_jwt_decoded')]
    public function onJwtDecoded(JWTDecodedEvent $e): void
    {
        if (($e->getPayload()['scope'] ?? null) !== self::SCOPE) {
            $e->markAsInvalid();
        }
    }
}
