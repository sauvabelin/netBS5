<?php

namespace NetBS\CoreBundle\Controller;

use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Exceptions\UserConstraintException;
use NetBS\CoreBundle\Model\XEditable;
use NetBS\CoreBundle\Service\FormTypesRegistrer;
use NetBS\SecureBundle\Mapping\BaseUser;
use NetBS\SecureBundle\Voter\CRUD;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Routing\Annotation\Route;

class XEditableController extends AbstractController
{
    #[Route('/utils/xeditable', name: 'netbs.core.xeditable.endpoint')]
    public function endpointAction(Request $request, EntityManagerInterface $em, PropertyAccessorInterface $accessor, FormTypesRegistrer $registrer, LoggerInterface $logger)
    {
        try {
            $xeditable  = new XEditable($request);
            $item       = $em->find(base64_decode($xeditable->getData('itemClass')), $xeditable->getId());
            $typeClass  = $this->findType($xeditable->getData('type'), $registrer);

            if(!$this->isGranted(CRUD::UPDATE, $item))
                return new JsonResponse(['message' => "Vous n'avez pas le droit de modifier cet élément."], 403);

            // The client picks the field: on accounts, anything not listed in
            // SELF_EDITABLE_FIELDS (roles, flags, linked membre…) is admin-only.
            if($item instanceof BaseUser && !$this->isGranted('ROLE_ADMIN')
                && !in_array(strtolower($xeditable->getField()), array_map('strtolower', BaseUser::SELF_EDITABLE_FIELDS), true))
                return new JsonResponse(['message' => "Vous n'avez pas le droit de modifier cet élément."], 403);

            // The account email changes through "Mon compte" (verified link) or the admin user
            // form (TwoFactorManager::onAdminEmailChange), never inline.
            if($item instanceof BaseUser && strtolower($xeditable->getField()) === 'email')
                return new JsonResponse(['message' => "Vous n'avez pas le droit de modifier cet élément."], 403);

            $form       = $this->createFormBuilder($item, array('csrf_protection' => false))
                ->add($xeditable->getField(), $typeClass, $xeditable->getTypeOptions())
                ->getForm();

            $form->submit(array($xeditable->getField() => $xeditable->getFinalValue()));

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

            $value = $accessor->getValue($item, $xeditable->getField());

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

    private function findType($name, FormTypesRegistrer $registrer) {
        $baseClass = "Symfony\\Component\\Form\\Extension\\Core\\Type\\" . ucfirst($name) . "Type";
        if (class_exists($baseClass)) return $baseClass;
        $typeClassName = str_replace('_', '', ucwords($name, '_'));
        foreach ($registrer->getTypes() as $typeClass) {
            $clsNameData = explode('\\', get_class($typeClass));
            $clsName = array_pop($clsNameData);
            if ($clsName === $typeClassName . "Type") return get_class($typeClass);
        }
        throw new \Exception("Impossible to map x-editable $name to symfony type");
    }
}
