<?php

declare(strict_types=1);

namespace Iacopo\MailingBundle\Form;

use Iacopo\MailingBundle\Entity\MailingTarget;
use NetBS\CoreBundle\Form\Type\RuleType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** The rule of a "Règle" recipient, edited in its own (wide) modal. */
class MailingRuleTargetType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('targetRuleJson', RuleType::class, [
            'context'    => 'membre',
            'label'      => 'Membres',
            'empty_text' => 'Choisissez au moins une condition.',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => MailingTarget::class]);
    }
}
