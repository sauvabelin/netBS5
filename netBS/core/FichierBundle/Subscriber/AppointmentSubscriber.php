<?php

namespace NetBS\FichierBundle\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use NetBS\CoreBundle\Exceptions\UserConstraintException;
use NetBS\CoreBundle\Utils\DoctrineListenerPriority;
use NetBS\FichierBundle\Mapping\BaseAttribution;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\TwoFactor\SensitiveRoles;
use NetBS\SecureBundle\Voter\CRUD;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * An attribution gives the roles of its fonction. The SG is trusted to appoint anyone; below them,
 * nobody gives a sensitive role they do not hold, nor a right they do not have over the groupe.
 *
 * Only new attributions: below the SG, BaseAttribution's User constraint refuses any change.
 */
#[AsDoctrineListener(event: Events::prePersist, priority: DoctrineListenerPriority::BEFORE_GEDMO)]
class AppointmentSubscriber
{
    public function __construct(
        private readonly TokenStorageInterface $storage,
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly SensitiveRoles $sensitiveRoles,
    ) {
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $attribution = $args->getObject();
        $user        = $this->storage->getToken()?->getUser();

        // No user: a command, not someone appointing.
        if(!$attribution instanceof BaseAttribution || !$user instanceof BaseUser || $user->hasRole('ROLE_SG'))
            return;

        $given = [];
        foreach($attribution->getFonction()?->getRoles() ?? [] as $role)
            foreach($role->getChildrenRecursive() as $implied)
                $given[] = $implied->getRole();

        $refused = array_diff(array_intersect($this->sensitiveRoles->names(), $given), $user->getRolesAsString());

        foreach(CRUD::toArray() as $operation)
            if(in_array('ROLE_' . strtoupper($operation), $given, true) && !$this->authorization->isGranted($operation, $attribution->getGroupe()))
                $refused[] = $operation;

        if($refused)
            throw new UserConstraintException("Cette fonction donne des droits que vous n'avez pas : demandez au SG de l'attribuer.");
    }
}
