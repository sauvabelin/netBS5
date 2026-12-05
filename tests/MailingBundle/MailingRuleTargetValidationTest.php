<?php

declare(strict_types=1);

namespace App\Tests\MailingBundle;

use App\Entity\BSUser;
use App\Repository\BSUserRepository;
use App\Tests\Support\FichierRowsTrait;
use App\Tests\Support\InMemoryFichierTrait;
use Doctrine\ORM\EntityManagerInterface;
use Iacopo\MailingBundle\Entity\MailingList;
use Iacopo\MailingBundle\Entity\MailingTarget;
use Iacopo\MailingBundle\Rule\MailingTargetRuleLabeler;
use Iacopo\MailingBundle\Service\BrokenMailingRuleException;
use Iacopo\MailingBundle\Service\MailingTargetResolver;
use NetBS\CoreBundle\Rule\Rule;
use NetBS\CoreBundle\Rule\RuleCondition;
use NetBS\CoreBundle\Rule\RuleEvaluator;
use NetBS\CoreBundle\Rule\RuleGroup;
use NetBS\CoreBundle\Rule\RuleValidator;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Rule recipients against the real rule services and test database. */
final class MailingRuleTargetValidationTest extends KernelTestCase
{
    use FichierRowsTrait, InMemoryFichierTrait;

    private EntityManagerInterface $em;
    private ?MailingList $persisted = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        if ($this->persisted !== null) {
            $this->em->remove($this->em->find(MailingList::class, $this->persisted->getId()));
            $this->em->flush();
        }
        $this->removeFichierRows($this->em);
        parent::tearDown();
    }

    public function test_rule_referencing_a_deleted_fonction_is_broken(): void
    {
        $fonction = $this->createFonction($this->em);
        $deletedId = $fonction->getId();
        $this->em->remove($fonction);
        $this->em->flush();

        $user = (new BSUser())->setEmail('a@x.ch');
        $user->setMembre($this->membre(1));
        $users = $this->createMock(BSUserRepository::class);
        $users->method('findMailableWithMembre')->willReturn([$user]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($users);

        $resolver = new MailingTargetResolver(
            $em,
            new NullLogger(),
            self::getContainer()->get(RuleEvaluator::class),
            self::getContainer()->get(RuleValidator::class),
        );

        $list = (new MailingList())->setName('Chefs')->setBaseAddress('chefs@sauvabelin.ch');
        $target = (new MailingTarget())->setType(MailingTarget::TYPE_RULE);
        $target->setTargetRuleJson(Rule::blocks(new RuleGroup('and', [
            new RuleCondition('membre.fonctions', ['fonctions' => [$deletedId]]),
        ]))->toJson());
        $list->addTarget($target);

        $this->expectException(BrokenMailingRuleException::class);
        $resolver->resolveMailingList($list);
    }

    public function test_find_broken_rule_reports_only_active_lists(): void
    {
        $fonction = $this->createFonction($this->em);
        $deletedId = $fonction->getId();
        $this->em->remove($fonction);
        $this->em->flush();

        $list = (new MailingList())->setName('Chefs')->setBaseAddress('broken-rule-test@sauvabelin.ch');
        $target = (new MailingTarget())->setType(MailingTarget::TYPE_RULE);
        $target->setTargetRuleJson(Rule::blocks(new RuleGroup('and', [
            new RuleCondition('membre.fonctions', ['fonctions' => [$deletedId]]),
        ]))->toJson());
        $list->addTarget($target);
        $list->setActive(false);
        $this->em->persist($list);
        $this->em->flush();
        $this->persisted = $list;

        $resolver = self::getContainer()->get(MailingTargetResolver::class);
        $this->assertNull($resolver->findBrokenRule());

        $list->setActive(true);
        $this->em->flush();
        $this->assertSame($list->getId(), $resolver->findBrokenRule()?->getMailingList()->getId());
    }

    public function test_labeler_claims_rule_of_a_mailing_target(): void
    {
        $list = (new MailingList())->setName('Chefs')->setBaseAddress('rule-labeler-test@sauvabelin.ch');
        $target = (new MailingTarget())->setType(MailingTarget::TYPE_RULE);
        $target->setTargetRuleJson(Rule::expert('true')->toJson());
        $list->addTarget($target);
        $this->em->persist($list);
        $this->em->flush();
        $this->persisted = $list;

        $labeler = self::getContainer()->get(MailingTargetRuleLabeler::class);

        $this->assertNotNull($labeler->label($target->getTargetRule()));
    }
}
