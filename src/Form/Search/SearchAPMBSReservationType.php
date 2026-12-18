<?php

namespace App\Form\Search;

use App\Entity\Cabane;
use App\Model\SearchAPMBSReservation;
use NetBS\CoreBundle\Form\Type\AjaxSelect2DocumentType;
use NetBS\CoreBundle\Form\Type\DatepickerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SearchAPMBSReservationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        parent::buildForm($builder, $options);

        $builder
             ->add('cabane', AjaxSelect2DocumentType::class, array(
                'label'     => 'Cabane',
                'class'     => Cabane::class,
                'required'  => false
            ))
            ->add('status', SearchAPMBSReservationStatusType::class, [
                "label" => "Statut",
            ])
            ->add('start', DatepickerType::class, array(
                'label'     => 'Date de début',
                'required'  => false
            ))
            ->add('end', DatepickerType::class, array(
                'label'     => 'Date de fin',
                'required'  => false
            ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(array(
            'data_class' => SearchAPMBSReservation::class
        ));
    }
}
