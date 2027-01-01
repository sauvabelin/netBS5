<?php

namespace NetBS\CoreBundle\Controller;

use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\CoreBundle\Exceptions\UserConstraintException;
use NetBS\CoreBundle\Form\Type\AjaxSelect2DocumentType;
use NetBS\CoreBundle\Form\Type\DatepickerType;
use NetBS\CoreBundle\Form\Type\SwitchType;
use NetBS\CoreBundle\Model\XEditable;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\Voter\CRUD;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Routing\Annotation\Route;

class XEditableController extends AbstractController
{
    /**
     * The types the inline theme is used with. The client picks the type, and others find or
     * edit records on their own, out of reach of the checks on linked records (FamilleType...).
     */
    private const TYPES = [
        'text'                  => TextType::class,
        'textarea'              => TextareaType::class,
        'email'                 => EmailType::class,
        'number'                => NumberType::class,
        'choice'                => ChoiceType::class,
        'switch'                => SwitchType::class,
        'datepicker'            => DatepickerType::class,
        'ajax_select2_document' => AjaxSelect2DocumentType::class,
    ];

    #[Route('/utils/xeditable', name: 'netbs.core.xeditable.endpoint')]
    public function endpointAction(Request $request, EntityManagerInterface $em, PropertyAccessorInterface $accessor, LoggerInterface $logger)
    {
        try {
            $xeditable  = new XEditable($request);
            $item       = $em->find(base64_decode($xeditable->getData('itemClass')), $xeditable->getId());
            $typeClass  = self::TYPES[$xeditable->getData('type')] ?? null;
            $field      = $xeditable->getField();

            // The client picks the field, so accounts are admin-only inline. The email changes
            // through "Mon compte" (verified link) or the admin user form
            // (TwoFactorManager::onAdminEmailChange), never inline. Only exact column names:
            // PropertyAccessor also finds setEmail() for "_email".
            // A list shows the names behind the ids it holds, so only DynamicListManager::addItemToList,
            // which checks each one, may fill it or set its class.
            if(!$typeClass
                || !$this->isGranted(CRUD::UPDATE, $item)
                || ($item instanceof BaseUser && (!$this->isGranted('ROLE_ADMIN') || $field === 'email' || !$em->getClassMetadata($item::class)->hasField($field)))
                || ($item instanceof DynamicList && $field !== 'name'))
                return new JsonResponse(['message' => "Vous n'avez pas le droit de modifier cet élément."], 403);

            // A link held by the other record (Famille::$geniteurs) would change that record.
            // AjaxSelect2DocumentType checks the linked records themselves.
            $options    = $xeditable->getTypeOptions();
            $metadata   = $em->getClassMetadata($item::class);
            if(isset($options['class']) && (!$metadata->hasAssociation($field) || $metadata->isAssociationInverseSide($field)))
                return new JsonResponse(['message' => "Vous n'avez pas le droit de lier cet élément."], 403);

            $form       = $this->createFormBuilder($item, array('csrf_protection' => false))
                ->add($field, $typeClass, $options)
                ->getForm();

            $form->submit(array($field => $xeditable->getFinalValue()));

            if (!$form->isValid()) {
                $str = "";
                foreach ($this->getErrorMessages($form) as $message) {
                    $str .= is_array($message) ? $message[0] : $message;
                }
                return new JsonResponse(['message' => $str], 400);
            }

            $item = $form->getData();
            $em->persist($item);
            $em->flush();

            $value = $accessor->getValue($item, $field);

            if (is_object($value) && method_exists($value, '__toString')) {
                $value = $value->__toString();
            } elseif (is_array($value) || $value instanceof Collection) {
                $rv = [];
                foreach ($value as $v) {
                    if (is_object($v)) {
                        $rv[] = $v->getId();
                    }
                }
                $value = implode(',', $rv);
            }

            return $this->json(['newValue' => $xeditable->getFinalValue(), 'newLabel' => $value]);
        } catch (UserConstraintException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 400);
        } catch (\Throwable $e) {
            $logger->error('XEditable endpoint failed: ' . $e->getMessage(), ['exception' => $e]);
            return new JsonResponse(['message' => 'Erreur interne'], 500);
        }
    }

    /**
     * Retournes les erreurs du formulaire
     * @param \Symfony\Component\Form\Form $form
     * @return array
     */
    private function getErrorMessages(\Symfony\Component\Form\Form $form) {
        $errors = array();

        foreach ($form->getErrors() as $key => $error) {
            $errors[] = $error->getMessage();
        }

        foreach ($form->all() as $child) {
            if (!$child->isValid()) {
                $errors[$child->getName()] = $this->getErrorMessages($child);
            }
        }

        return $errors;
    }
}
