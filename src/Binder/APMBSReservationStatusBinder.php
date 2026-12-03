<?php

namespace App\Binder;

use App\Form\Search\SearchAPMBSReservationStatusType;
use Doctrine\ORM\QueryBuilder;
use NetBS\CoreBundle\Model\BaseBinder;
use Symfony\Component\Form\Form;

class APMBSReservationStatusBinder extends BaseBinder
{
    public function getType()
    {
        return SearchAPMBSReservationStatusType::class;
    }

    public function bind($alias, Form $form, QueryBuilder $builder)
    {
        $status = $form->getData();
        $field  = $alias . "." . $form->getName();

        // No status picked: restrict to pending and active reservations
        $builder->andWhere($builder->expr()->in($field, ':apmbs_reservation_statuses'))
            ->setParameter('apmbs_reservation_statuses', $status ? [$status] : SearchAPMBSReservationStatusType::DEFAULT_STATUSES);
    }
}
