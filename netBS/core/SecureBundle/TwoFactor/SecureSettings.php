<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\TwoFactor;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Settings\SettingsBuilder;
use NetBS\CoreBundle\Settings\SettingsProvider;
use NetBS\SecureBundle\Service\SecureConfig;

class SecureSettings implements SettingsProvider
{
    /** @var array<string,string>|null */
    private ?array $roleChoices = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecureConfig $config,
    ) {
    }

    public function define(SettingsBuilder $s): void
    {
        $s->section('securite', 'Sécurité')
            ->multiChoice(SensitiveRoles::NAMESPACE, SensitiveRoles::KEY, 'Rôles sensibles', $this->roleChoices(...),
                default: SensitiveRoles::DEFAULT,
                help: "Rôles listés par l'audit des accès, et qu'on ne peut attribuer sans les avoir soi-même, sauf le SG. Leurs détenteurs sans double authentification voient le rappel ci-dessous.")
            ->choice(TwoFactorReminder::NAMESPACE, TwoFactorReminder::KEY, 'Rappel de double authentification',
                ['on' => 'Activé', 'off' => 'Désactivé'], default: 'on',
                help: "À chaque connexion, un écran invite les détenteurs d'un rôle sensible sans double authentification à l'activer.");
    }

    /** @return array<string,string> */
    private function roleChoices(): array
    {
        if ($this->roleChoices !== null) {
            return $this->roleChoices;
        }

        $names = $this->em->getRepository($this->config->getRoleClass())->createQueryBuilder('r')
            ->select('r.role')
            ->orderBy('r.role')
            ->getQuery()->getSingleColumnResult();

        return $this->roleChoices = array_combine($names, $names);
    }
}
