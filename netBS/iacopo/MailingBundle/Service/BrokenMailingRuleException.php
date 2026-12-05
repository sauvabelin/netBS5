<?php

declare(strict_types=1);

namespace Iacopo\MailingBundle\Service;

use Iacopo\MailingBundle\Entity\MailingList;

/**
 * A rule recipient of a mailing list cannot be evaluated. The Postfix map is
 * not served at all then (like the LDAP sync), so the mail node keeps its
 * last good copy instead of silently dropping that rule's recipients.
 */
final class BrokenMailingRuleException extends \RuntimeException
{
    public function __construct(private readonly MailingList $mailingList, string $reason, ?\Throwable $previous = null)
    {
        parent::__construct(sprintf(
            'Liste "%s" (#%d) : règle de destinataires invalide : %s',
            $mailingList->getName(),
            $mailingList->getId(),
            $reason,
        ), 0, $previous);
    }

    /** For admin pages: what is wrong, and that every list is held back until it is fixed. */
    public function adminMessage(): string
    {
        return $this->getMessage() . " Les listes de diffusion ne sont plus mises à jour tant qu'elle n'est pas corrigée.";
    }

    public function getMailingList(): MailingList
    {
        return $this->mailingList;
    }
}
