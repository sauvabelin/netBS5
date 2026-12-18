<?php

namespace NetBS\SecureBundle;

use NetBS\SecureBundle\DependencyInjection\Compiler\RoleHierarchyPass;
use NetBS\SecureBundle\Doctrine\EncryptedStringType;
use NetBS\SecureBundle\TwoFactor\SecretBox;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

class NetBSSecureBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new RoleHierarchyPass());

    }

    public function boot(): void
    {
        // Resolved on first use, so the key is only required where an encrypted column is read or written.
        $container = $this->container;
        EncryptedStringType::useSecretBox(static fn (): SecretBox => $container->get(SecretBox::class));
    }
}
