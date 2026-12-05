<?php

namespace App\Form;

use App\Entity\APMBSReservation;
use NetBS\CoreBundle\Form\Type\SwitchType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class APMBSReservationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, ['label' => 'E-mail'])
            ->add('phone', TextType::class, ['label' => 'Téléphone'])
            ->add('rue', TextType::class, ['label' => 'Rue'])
            ->add('npa', TextType::class, ['label' => 'NPA'])
            ->add('localite', TextType::class, ['label' => 'Localité'])
            ->add('unite', TextType::class, ['label' => 'Unité'])
            ->add('description', TextareaType::class, ['label' => 'Message', 'required' => false])
            ->add('comment', TextareaType::class, ['label' => 'Remarques'])
            ->add('blockStartDay', SwitchType::class, ['label' => 'Bloquer le jour de début'])
            ->add('blockEndDay', SwitchType::class, ['label' => 'Bloquer le jour de fin'])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => APMBSReservation::class
        ]);
    }
}