<?php

namespace App\Security;

use App\Entity\BSUser;
use App\Repository\BSUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Resolves the permanent username ({@see BSUser::getUserIdentifier()}) carried
 * by JWTs and remember-me cookies. Typed login names go through
 * {@see LoginUsernameUserProvider} instead.
 */
class BSUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    public function __construct(
        protected readonly BSUserRepository $users,
        protected readonly EntityManagerInterface $em,
    )
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        return $this->found($this->users->findOneBy(['username' => $identifier]), $identifier);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof BSUser) {
            throw new UnsupportedUserException(sprintf('Unsupported user class "%s".', $user::class));
        }

        // By id, like Doctrine's entity provider: survives any rename.
        $fresh = $this->users->find($user->getId());
        // Deactivated since login: treat it as gone, so the open session is logged out.
        if ($fresh === null || !$fresh->getIsActive()) {
            $e = new UserNotFoundException();
            $e->setUserIdentifier($user->getUserIdentifier());
            throw $e;
        }

        return $fresh;
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof BSUser) {
            throw new UnsupportedUserException(sprintf('Unsupported user class "%s".', $user::class));
        }

        $user->setPassword($newHashedPassword);
        // The legacy salt only belongs to the old sha512 hash; bcrypt embeds its own.
        $user->setSalt(null);
        $this->em->flush();
    }

    public function supportsClass(string $class): bool
    {
        return $class === BSUser::class || is_subclass_of($class, BSUser::class);
    }

    protected function found(?BSUser $user, string $identifier): BSUser
    {
        if ($user === null) {
            $e = new UserNotFoundException();
            $e->setUserIdentifier($identifier);
            throw $e;
        }

        return $user;
    }
}
