<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Authenticated encryption (libsodium secretbox) for secrets stored at rest, such as
 * the TOTP shared secret. Format: "v1:" + base64(nonce . ciphertext).
 * Losing TWO_FACTOR_ENCRYPTION_KEY locks every TOTP user out: back it up.
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    private readonly string $key;

    public function __construct(#[Autowire('%env(TWO_FACTOR_ENCRYPTION_KEY)%')] string $key)
    {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('TWO_FACTOR_ENCRYPTION_KEY must be at least 32 characters.');
        }
        // Any long random string works: derive a key of exactly SODIUM_CRYPTO_SECRETBOX_KEYBYTES.
        $this->key = sodium_crypto_generichash($key, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plaintext, $nonce, $this->key));
    }

    /** @throws \UnexpectedValueException when the value is malformed, tampered with or under another key */
    public function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new \UnexpectedValueException('Encrypted value has an unknown format.');
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \UnexpectedValueException('Encrypted value is malformed.');
        }

        $plaintext = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if ($plaintext === false) {
            throw new \UnexpectedValueException('Encrypted value cannot be decrypted with the configured key.');
        }

        return $plaintext;
    }
}
