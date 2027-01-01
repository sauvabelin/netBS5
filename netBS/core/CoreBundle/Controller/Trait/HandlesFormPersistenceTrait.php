<?php

declare(strict_types=1);

namespace NetBS\CoreBundle\Controller\Trait;

use Doctrine\DBAL\Exception\ConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Form\FormResponseAttributes;
use NetBS\CoreBundle\Utils\ConstraintMessage;
use Psr\Log\LoggerInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;

trait HandlesFormPersistenceTrait
{
    protected function flushOrAttachConstraintError(
        EntityManagerInterface $em,
        FormInterface $form,
        LoggerInterface $logger,
        ?Request $request = null
    ): bool {
        try {
            $em->flush();
            return true;
        } catch (ConstraintViolationException $e) {
            $form->addError(new FormError(ConstraintMessage::for($e), cause: $e));
            $logger->error('Database constraint violation: ' . $e->getMessage(), ['exception' => $e]);
        }

        // Symfony's validator already ran and passed before flush() — its
        // POST_SUBMIT hook (InvalidFormStatusExtension) won't re-fire, so we
        // set the 422-trigger attribute by hand.
        if ($request !== null) {
            $request->attributes->set(FormResponseAttributes::ROOT_INVALID, true);
        }

        return false;
    }
}
