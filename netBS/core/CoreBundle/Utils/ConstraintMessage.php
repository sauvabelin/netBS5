<?php

declare(strict_types=1);

namespace NetBS\CoreBundle\Utils;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/** What to tell the user when the database refuses a value; the SQL detail belongs in the log. */
final class ConstraintMessage
{
    public static function for(\Throwable $exception): string
    {
        return match (true) {
            $exception instanceof UniqueConstraintViolationException => 'Une de ces valeurs existe déjà. Vérifiez les champs qui doivent être uniques.',
            $exception instanceof NotNullConstraintViolationException => "Un champ obligatoire n'a pas été renseigné.",
            $exception instanceof ForeignKeyConstraintViolationException => "Cet élément est encore utilisé ailleurs, ou fait référence à un élément qui n'existe plus.",
            default => "La base de données a refusé l'enregistrement.",
        };
    }
}
