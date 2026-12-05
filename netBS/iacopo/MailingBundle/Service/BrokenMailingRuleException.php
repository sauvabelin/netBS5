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
    public function __construct(private readonly MailingList $mailingList, \Throwable $previous)
    {
        parent::__construct(sprintf(
            'Liste "%s" (#%d) : règle de destinataires invalide : %s',
            $mailingList->getName(),
            $mailingList->getId(),
            ($previous->getPrevious() ?? $previous)->getMessage(),
        ), 0, $previous);
    }

    public function getMailingList(): MailingList
    {
        return $this->mailingList;
    }
}
