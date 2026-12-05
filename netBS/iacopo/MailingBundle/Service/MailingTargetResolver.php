<?php

namespace Iacopo\MailingBundle\Service;

use App\Entity\BSUser;
use Doctrine\ORM\EntityManagerInterface;
use Iacopo\MailingBundle\Entity\MailingList;
use Iacopo\MailingBundle\Entity\MailingTarget;
use NetBS\CoreBundle\Rule\InvalidRuleException;
use NetBS\CoreBundle\Rule\RuleEvaluationException;
use NetBS\CoreBundle\Rule\RuleEvaluator;
use NetBS\CoreBundle\Rule\RuleValidator;
use NetBS\FichierBundle\Entity\Attribution;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

class MailingTargetResolver implements ResetInterface
{
    private const MAX_NESTING_DEPTH = 10;

    private $entityManager;
    private $logger;

    /** @var BSUser[]|null users a rule recipient may select, loaded once per request (see reset()) */
    private ?array $mailableUsers = null;

    public function __construct(EntityManagerInterface $entityManager, LoggerInterface $logger, private readonly RuleEvaluator $ruleEvaluator, private readonly RuleValidator $ruleValidator)
    {
        $this->entityManager = $entityManager;
        $this->logger = $logger;
    }

    public function reset(): void
    {
        $this->mailableUsers = null;
    }

    /**
     * Without resolving anything: the first rule recipient of an active list
     * whose rule no longer validates (cheap check for admin pages; rules that
     * only fail at evaluation are caught when the map is built).
     */
    public function findBrokenRule(): ?BrokenMailingRuleException
    {
        $targets = $this->entityManager->getRepository(MailingTarget::class)->createQueryBuilder('t')
            ->addSelect('l', 'r')
            ->join('t.mailingList', 'l')
            ->join('t.targetRule', 'r')
            ->where('l.active = true')
            ->getQuery()
            ->getResult();

        foreach ($targets as $target) {
            $problem = $this->ruleProblem($target);
            if ($problem !== null) {
                return new BrokenMailingRuleException($target->getMailingList(), $problem);
            }
        }

        return null;
    }

    /** As for LDAP: a rule that no longer validates (e.g. a deleted fonction, which would otherwise just match nobody) is broken, not empty. */
    private function ruleProblem(MailingTarget $target): ?string
    {
        return $this->ruleValidator->validate($target->getTargetRule()->getDefinition(), 'membre', false)[0] ?? null;
    }

    /**
     * Emails of the mailable users whose membre matches the target's rule.
     *
     * @throws BrokenMailingRuleException when the rule cannot be evaluated
     */
    private function resolveRule(MailingTarget $target): array
    {
        $stored = $target->getTargetRule();
        if ($stored === null) {
            return [];
        }

        $problem = $this->ruleProblem($target);
        if ($problem !== null) {
            throw new BrokenMailingRuleException($target->getMailingList(), $problem);
        }

        $this->mailableUsers ??= $this->entityManager->getRepository(BSUser::class)->findMailableWithMembre();

        $emails = [];
        try {
            $rule = $stored->rule();
            foreach ($this->mailableUsers as $user) {
                if ($this->ruleEvaluator->matchesStrict($rule, 'membre', $user->getMembre())) {
                    $emails[] = $user->getEmail();
                }
            }
        } catch (RuleEvaluationException|InvalidRuleException $e) {
            throw new BrokenMailingRuleException($target->getMailingList(), ($e->getPrevious() ?? $e)->getMessage(), $e);
        }

        return $emails;
    }

    /**
     * Batch load the active users of a collection of membres (fixes N+1 query
     * problem). Deactivated accounts get no list mail.
     *
     * @param array $membres Array of membre entities
     * @return array Associative array indexed by membre ID
     */
    private function getUsersForMembres(array $membres): array
    {
        if (empty($membres)) {
            return [];
        }

        $users = $this->entityManager
            ->getRepository(BSUser::class)
            ->createQueryBuilder('u')
            ->where('u.membre IN (:membres)')
            ->andWhere('u.isActive = true')
            ->setParameter('membres', $membres)
            ->getQuery()
            ->getResult();

        // Index by membre ID for O(1) lookup
        $usersByMembreId = [];
        foreach ($users as $user) {
            if ($user->getMembre()) {
                $usersByMembreId[$user->getMembre()->getId()] = $user;
            }
        }
        return $usersByMembreId;
    }
    /**
     * Resolve a single target to an array of email addresses
     *
     * @param MailingTarget $target
     * @param array $visitedListIds Track visited lists to prevent circular references
     * @param int $depth Current nesting depth
     * @return array Array of email addresses
     */
    private function resolveTargetInternal(MailingTarget $target, array $visitedListIds = [], int $depth = 0): array
    {
        $emails = [];

        switch ($target->getType()) {
            case MailingTarget::TYPE_EMAIL:
                if ($target->getTargetEmail()) {
                    $emails[] = $target->getTargetEmail();
                }
                break;

            case MailingTarget::TYPE_USER:
                $user = $target->getTargetUser();
                if ($user && $user->getIsActive()) {
                    // Use getEmail() directly - NEVER fall back to membre email
                    $email = $user->getEmail();
                    if ($email) {
                        $emails[] = $email;
                    }
                }
                break;

            case MailingTarget::TYPE_UNITE:
                $group = $target->getTargetGroup();
                if ($group) {
                    // Collect all membres first
                    $membres = [];
                    foreach ($group->getActivesAttributions() as $attribution) {
                        $membre = $attribution->getMembre();
                        if ($membre) {
                            $membres[] = $membre;
                        }
                    }

                    // Batch load users (fixes N+1 query problem)
                    $usersByMembreId = $this->getUsersForMembres($membres);

                    // Extract emails from loaded users
                    foreach ($membres as $membre) {
                        $user = $usersByMembreId[$membre->getId()] ?? null;
                        if ($user) {
                            $email = $user->getEmail();
                            if ($email) {
                                $emails[] = $email;
                            }
                        }
                    }
                }
                break;

            case MailingTarget::TYPE_ROLE:
                $fonction = $target->getTargetFonction();
                if ($fonction) {
                    // Get all active attributions with this fonction
                    $attributions = $this->entityManager
                        ->getRepository(Attribution::class)
                        ->createQueryBuilder('a')
                        ->where('a.fonction = :fonction')
                        ->setParameter('fonction', $fonction)
                        ->getQuery()
                        ->getResult();

                    // Collect all membres from active attributions first
                    $membres = [];
                    foreach ($attributions as $attribution) {
                        if ($attribution->isActive()) {
                            $membre = $attribution->getMembre();
                            if ($membre) {
                                $membres[] = $membre;
                            }
                        }
                    }

                    // Batch load users (fixes N+1 query problem)
                    $usersByMembreId = $this->getUsersForMembres($membres);

                    // Extract emails from loaded users
                    foreach ($membres as $membre) {
                        $user = $usersByMembreId[$membre->getId()] ?? null;
                        if ($user) {
                            $email = $user->getEmail();
                            if ($email) {
                                $emails[] = $email;
                            }
                        }
                    }
                }
                break;

            case MailingTarget::TYPE_LIST:
                $nestedList = $target->getTargetList();
                // Switching a list off removes its members from every list nesting it.
                if ($nestedList && $nestedList->isActive()) {
                    $nestedListId = $nestedList->getId();
                    // Check for circular reference
                    if (!in_array($nestedListId, $visitedListIds)) {
                        // Recursively resolve the nested list with updated visited list and incremented depth
                        $emails = array_merge($emails, $this->resolveMailingListInternal($nestedList, $visitedListIds, $depth + 1));
                    }
                }
                break;

            case MailingTarget::TYPE_RULE:
                $emails = $this->resolveRule($target);
                break;
        }

        // Addresses are case-insensitive; normalise so counts match the Postfix export.
        return array_values(array_unique(array_map(
            static fn (string $email): string => strtolower(trim($email)),
            $emails,
        )));
    }

    /**
     * Resolve a single target to an array of email addresses
     *
     * @param MailingTarget $target
     * @return array Array of email addresses
     */
    public function resolveTarget(MailingTarget $target): array
    {
        return $this->resolveTargetInternal($target, []);
    }

    /**
     * Resolve all targets in a mailing list to unique email addresses (internal with circular reference protection)
     *
     * @param MailingList $mailingList
     * @param array $visitedListIds Track visited lists to prevent circular references
     * @param int $depth Current nesting depth
     * @return array Array of unique email addresses
     */
    private function resolveMailingListInternal(MailingList $mailingList, array $visitedListIds = [], int $depth = 0): array
    {
        // Check max nesting depth to prevent excessive recursion
        if ($depth >= self::MAX_NESTING_DEPTH) {
            $this->logger->warning('Mailing list nesting depth exceeded', [
                'list_id' => $mailingList->getId(),
                'list_name' => $mailingList->getName(),
                'depth' => $depth
            ]);
            return [];
        }

        $allEmails = [];

        // Add current list to visited
        $visitedListIds[] = $mailingList->getId();

        foreach ($mailingList->getTargets() as $target) {
            $emails = $this->resolveTargetInternal($target, $visitedListIds, $depth);
            $allEmails = array_merge($allEmails, $emails);
        }

        return array_values(array_unique($allEmails));
    }

    /**
     * Resolve all targets in a mailing list to unique email addresses
     *
     * @param MailingList $mailingList
     * @return array Array of unique email addresses
     */
    public function resolveMailingList(MailingList $mailingList): array
    {
        return $this->resolveMailingListInternal($mailingList, []);
    }

    /**
     * Count unique email addresses for a single target
     *
     * @param MailingTarget $target
     * @return int
     */
    public function countTarget(MailingTarget $target): int
    {
        return count($this->resolveTarget($target));
    }

    /**
     * Count total unique email addresses in a mailing list
     *
     * @param MailingList $mailingList
     * @return int
     */
    public function countMailingList(MailingList $mailingList): int
    {
        return count($this->resolveMailingList($mailingList));
    }
}
