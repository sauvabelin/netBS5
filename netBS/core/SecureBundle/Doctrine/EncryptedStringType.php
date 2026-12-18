<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;
use NetBS\SecureBundle\TwoFactor\SecretBox;

/**
 * A VARCHAR holding a SecretBox ciphertext: plaintext in PHP, encrypted in the database.
 * DBAL builds types itself, so the cipher is handed over by NetBSSecureBundle::boot(),
 * lazily, so commands that never touch an encrypted column don't need the key.
 */
final class EncryptedStringType extends StringType
{
    public const NAME = 'encrypted_string';

    /** @var (\Closure(): SecretBox)|null */
    private static ?\Closure $secretBoxFactory = null;

    /** @param \Closure(): SecretBox $factory */
    public static function useSecretBox(\Closure $factory): void
    {
        self::$secretBoxFactory = $factory;
    }

    public function convertToDatabaseValue($value, AbstractPlatform $platform): ?string
    {
        return $value === null ? null : self::secretBox()->encrypt((string) $value);
    }

    public function convertToPHPValue($value, AbstractPlatform $platform): ?string
    {
        return $value === null ? null : self::secretBox()->decrypt((string) $value);
    }

    public function getName(): string
    {
        return self::NAME;
    }

    private static function secretBox(): SecretBox
    {
        if (self::$secretBoxFactory === null) {
            throw new \LogicException('EncryptedStringType used before NetBSSecureBundle booted.');
        }

        return (self::$secretBoxFactory)();
    }
}
