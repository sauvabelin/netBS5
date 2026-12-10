<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\Mapping\BaseUser;
use ParagonIE\ConstantTime\Base32;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Ten single-use recovery codes per user, stored only as hashes (the
 * `backup_code` password hasher). scheb accepts them in place of any provider's code.
 */
final class BackupCodeManager implements BackupCodeManagerInterface
{
    public const COUNT = 10;

    /** 5 random bytes = 8 base32 characters (40 bits). */
    private const PATTERN = '/^[a-z2-7]{8}$/';

    /**
     * scheb calls isBackupCode() then invalidateBackupCode() with the same code: remember
     * the match so the (deliberately slow) hashes are only verified once.
     *
     * @var \WeakMap<BaseUser, array{code: string, hashes: string[], index: int|null}>
     */
    private \WeakMap $lastMatch;

    public function __construct(
        private readonly PasswordHasherFactoryInterface $hasherFactory,
        private readonly EntityManagerInterface $em,
    ) {
        $this->lastMatch = new \WeakMap();
    }

    public function isBackupCode(object $user, string $code): bool
    {
        return $this->findHashIndex($user, $code) !== null;
    }

    public function invalidateBackupCode(object $user, string $code): void
    {
        $index = $this->findHashIndex($user, $code);
        if ($index === null) {
            return;
        }

        $hashes = $user->getBackupCodeHashes();
        unset($hashes[$index]);
        $user->setBackupCodeHashes($hashes);
        $this->em->flush();
    }

    /**
     * Replaces the user's codes with a fresh set and returns them in clear —
     * the only time they are ever readable. The caller flushes.
     *
     * @return string[]
     */
    public function generate(BaseUser $user): array
    {
        $hasher = $this->hasher();
        $codes = [];
        $hashes = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $raw = strtolower(rtrim(Base32::encodeUnpadded(random_bytes(5)), '='));
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4);
            $hashes[] = $hasher->hash($raw);
        }
        $user->setBackupCodeHashes($hashes);

        return $codes;
    }

    private function findHashIndex(object $user, string $code): ?int
    {
        if (!$user instanceof BaseUser) {
            return null;
        }

        $normalized = strtolower(str_replace([' ', '-'], '', $code));
        // Login codes (digits only) can never be backup codes: skip the hashing.
        if (preg_match(self::PATTERN, $normalized) !== 1) {
            return null;
        }

        $hashes = $user->getBackupCodeHashes();
        $last = $this->lastMatch[$user] ?? null;
        // Reused only while the user's codes are exactly those that were checked.
        if ($last !== null && $last['code'] === $normalized && $last['hashes'] === $hashes) {
            return $last['index'];
        }

        $match = null;
        $hasher = $this->hasher();
        foreach ($hashes as $index => $hash) {
            if ($hasher->verify($hash, $normalized)) {
                $match = $index;
                break;
            }
        }
        $this->lastMatch[$user] = ['code' => $normalized, 'hashes' => $hashes, 'index' => $match];

        return $match;
    }

    private function hasher(): PasswordHasherInterface
    {
        return $this->hasherFactory->getPasswordHasher('backup_code');
    }
}
