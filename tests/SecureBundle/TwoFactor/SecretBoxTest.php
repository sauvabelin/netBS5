<?php

declare(strict_types=1);

namespace App\Tests\SecureBundle\TwoFactor;

use NetBS\SecureBundle\TwoFactor\SecretBox;
use PHPUnit\Framework\TestCase;

final class SecretBoxTest extends TestCase
{
    private const KEY = 'test-key-0123456789abcdef0123456789abcdef';

    public function testRoundTripsWithoutStoringThePlaintext(): void
    {
        $box = new SecretBox(self::KEY);
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

        $first = $box->encrypt($secret);
        $second = $box->encrypt($secret);

        self::assertStringNotContainsString($secret, $first);
        self::assertNotSame($first, $second, 'each encryption uses a fresh nonce');
        self::assertSame($secret, $box->decrypt($first));
        self::assertLessThanOrEqual(255, strlen($first), 'fits the totp_secret column');
    }

    /** @return iterable<string, array{\Closure(string): string}> */
    public static function corruptions(): iterable
    {
        yield 'tampered' => [static function (string $stored): string {
            $raw = base64_decode(substr($stored, 3), true);
            $raw[-1] = $raw[-1] ^ "\x01";

            return 'v1:' . base64_encode($raw);
        }];
        yield 'other key' => [static fn (string $stored): string => (new SecretBox('another-key-0123456789abcdef0123456789'))
            ->encrypt('JBSWY3DPEHPK3PXP')];
        yield 'plaintext' => [static fn (): string => 'JBSWY3DPEHPK3PXP'];
        yield 'truncated' => [static fn (string $stored): string => substr($stored, 0, 10)];
    }

    /** @dataProvider corruptions */
    public function testRejectsAnythingItDidNotEncrypt(\Closure $corrupt): void
    {
        $box = new SecretBox(self::KEY);

        $this->expectException(\UnexpectedValueException::class);
        $box->decrypt($corrupt($box->encrypt('JBSWY3DPEHPK3PXP')));
    }
}
