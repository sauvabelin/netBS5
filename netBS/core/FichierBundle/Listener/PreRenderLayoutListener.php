<?php

namespace NetBS\FichierBundle\Listener;

use NetBS\CoreBundle\Block\CardBlock;
use NetBS\CoreBundle\Event\PreRenderLayoutEvent;
use NetBS\FichierBundle\Service\MesUnitesResolver;
use NetBS\SecureBundle\Mapping\BaseUser;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class PreRenderLayoutListener
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly RequestStack $requestStack,
        private readonly MesUnitesResolver $resolver,
        private readonly UrlGeneratorInterface $router,
    ) {}

    public function preRender(PreRenderLayoutEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if ($request === null || $request->attributes->get('_route') !== 'netbs.core.home.dashboard') {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof BaseUser) {
            return;
        }

        $col = $event->getConfigurator()
            ->getRow(0)
            ->addColumn(0, 4, 5, 12);

        foreach ($this->resolver->resolveFor($user) as $root) {
            $col->addRow()->addColumn(0, 12)->setBlock(CardBlock::class, [
                'title'    => (string) $root->group->getNom(),
                'titleUrl' => $this->router->generate('netbs.fichier.groupe.page_groupe', ['id' => $root->group->getId()]),
                'template' => '@NetBSFichier/dashboard/mes_unites_root.block.twig',
                'params'   => ['root' => $root],
            ]);
        }
    }
}
