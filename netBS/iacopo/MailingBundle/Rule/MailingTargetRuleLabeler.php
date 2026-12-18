<?php

declare(strict_types=1);

namespace Iacopo\MailingBundle\Rule;

use Doctrine\ORM\EntityManagerInterface;
use Iacopo\MailingBundle\Entity\MailingTarget;
use NetBS\CoreBundle\Entity\StoredRule;
use NetBS\CoreBundle\Rule\RuleOwnerLabeler;

/** Names the mailing list owning a rule recipient (netbs:rules:check, rule listings). */
class MailingTargetRuleLabeler implements RuleOwnerLabeler
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function label(StoredRule $rule): ?string
    {
        if ($rule->getId() === null) {
            return null;
        }

        $target = $this->em->getRepository(MailingTarget::class)->findOneBy(['targetRule' => $rule]);

        return $target ? sprintf('Liste de diffusion « %s » : destinataires par règle', $target->getMailingList()?->getName()) : null;
    }
}
