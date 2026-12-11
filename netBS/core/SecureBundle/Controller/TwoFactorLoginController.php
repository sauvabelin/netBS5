<?php

declare(strict_types=1);

namespace NetBS\SecureBundle\Controller;

use Scheb\TwoFactorBundle\Controller\FormController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;

/**
 * Routes of the login code step (scheb/2fa, `two_factor` in security.yaml).
 * The form is rendered by scheb's own controller (provider, CSRF, trusted-browser
 * option, template from scheb_2fa.yaml); the check path is handled by the firewall.
 */
class TwoFactorLoginController
{
    #[Route('/2fa', name: 'netbs.secure.two_factor.form', methods: ['GET'])]
    public function form(
        Request $request,
        #[Autowire(service: 'scheb_two_factor.form_controller')]
        FormController $formController,
    ): Response {
        return $formController->form($request);
    }

    #[Route('/2fa/check', name: 'netbs.secure.two_factor.check', methods: ['POST'])]
    public function check(): never
    {
        throw new \LogicException('The 2FA check path is handled by the netbs firewall.');
    }
}
