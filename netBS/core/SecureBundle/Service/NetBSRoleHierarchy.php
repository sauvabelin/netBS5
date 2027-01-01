<?php

namespace NetBS\SecureBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\SecureBundle\Entity\Role;
use NetBS\SecureBundle\Mapping\BaseRole;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

class NetBSRoleHierarchy implements RoleHierarchyInterface
{
    private $roles;

    public function __construct(EntityManagerInterface $entityManager)
    {
        // With their children: reading them role by role takes one query each, on every page.
        $this->roles = $entityManager
            ->createQuery('SELECT r, c FROM ' . Role::class . ' r LEFT JOIN r.children c')
            ->getResult();
    }

    /**
     * A role reaches itself and every role below it (its children, recursively).
     *
     * @param string[] $roles role names
     *
     * @return string[]
     */
    public function getReachableRoleNames(array $roles): array
    {
        $byName = [];
        foreach ($this->roles as $role) {
            $byName[$role->getRole()] = $role;
        }

        $reachable = [];
        foreach ($roles as $name) {
            $name = $name instanceof BaseRole ? $name->getRole() : (string) $name;
            if (!isset($byName[$name])) {
                $reachable[$name] = true;
                continue;
            }
            foreach ($byName[$name]->getChildrenRecursive() as $implied) {
                $reachable[$implied->getRole()] = true;
            }
        }

        return array_keys($reachable);
    }
}
