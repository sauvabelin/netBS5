<?php

declare(strict_types=1);

namespace App\Tests\MailingBundle;

use App\Entity\BSUser;
use App\Repository\BSUserRepository;
use App\Tests\Support\InMemoryFichierTrait;
use App\Tests\Support\RealRuleEngineTrait;
use Doctrine\ORM\EntityManagerInterface;
use Iacopo\MailingBundle\Api\PostfixMapController;
use Iacopo\MailingBundle\Command\ExportPostfixMapCommand;
use Iacopo\MailingBundle\Entity\MailingList;
use Iacopo\MailingBundle\Entity\MailingTarget;
use Iacopo\MailingBundle\Repository\MailingListRepository;
use Iacopo\MailingBundle\Service\BrokenMailingRuleException;
use Iacopo\MailingBundle\Service\MailingDomains;
use Iacopo\MailingBundle\Service\MailingTargetResolver;
use Iacopo\MailingBundle\Service\PostfixVirtualMapBuilder;
use NetBS\CoreBundle\Rule\Rule;
use NetBS\CoreBundle\Rule\RuleCondition;
use NetBS\CoreBundle\Rule\RuleGroup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class MailingRuleTargetTest extends TestCase
{
    use InMemoryFichierTrait, RealRuleEngineTrait;

    public function test_rule_target_resolves_matching_users_emails(): void
    {
        $resolver = $this->resolver([$this->user(1, 'a@x.ch'), $this->user(2, 'b@x.ch'), $this->user(3, 'c@x.ch')]);

        $list = $this->list(1);
        $list->addTarget($this->ruleTarget(Rule::expert('membre.getId() in [1, 3]')->toJson()));

        $this->assertSame(['a@x.ch', 'c@x.ch'], $resolver->resolveMailingList($list));
    }

    public function test_rule_and_user_target_on_same_person_dedupe(): void
    {
        $resolver = $this->resolver([$this->user(1, 'a@x.ch'), $this->user(2, 'b@x.ch'), $this->user(3, 'c@x.ch')]);

        $list = $this->list(1);
        $list->addTarget((new MailingTarget())->setType(MailingTarget::TYPE_USER)->setTargetUser($this->user(9, ' A@X.ch')));
        $list->addTarget($this->ruleTarget(Rule::expert('membre.getId() <= 2')->toJson()));

        $this->assertSame(['a@x.ch', 'b@x.ch'], $resolver->resolveMailingList($list));
    }

    public function test_broken_rule_throws_with_list(): void
    {
        $resolver = $this->resolver([$this->user(1, 'a@x.ch')]);
        $list = $this->list(1);
        $list->addTarget($this->ruleTarget($this->brokenRule()));

        try {
            $resolver->resolveMailingList($list);
            $this->fail('Expected BrokenMailingRuleException');
        } catch (BrokenMailingRuleException $e) {
            $this->assertSame($list, $e->getMailingList());
        }
    }

    public function test_broken_rule_in_nested_list_throws(): void
    {
        $resolver = $this->resolver([$this->user(1, 'a@x.ch')]);
        $nested = $this->list(2);
        $nested->addTarget($this->ruleTarget($this->brokenRule()));
        $list = $this->list(1);
        $list->addTarget((new MailingTarget())->setType(MailingTarget::TYPE_LIST)->setTargetList($nested));

        $this->expectException(BrokenMailingRuleException::class);
        $resolver->resolveMailingList($list);
    }

    public function test_broken_rule_in_inactive_nested_list_is_ignored(): void
    {
        $resolver = $this->resolver([$this->user(1, 'a@x.ch')]);
        $nested = $this->list(2);
        $nested->addTarget($this->ruleTarget($this->brokenRule()));
        $nested->setActive(false);
        $list = $this->list(1);
        $list->addTarget((new MailingTarget())->setType(MailingTarget::TYPE_LIST)->setTargetList($nested));

        $this->assertSame([], $resolver->resolveMailingList($list));
    }

    public function test_endpoint_returns_503_and_command_fails_on_broken_rule(): void
    {
        $list = $this->list(1);
        $repository = $this->createMock(MailingListRepository::class);
        $repository->method('findBy')->willReturn([$list]);
        $resolver = $this->createMock(MailingTargetResolver::class);
        $resolver->method('resolveMailingList')
            ->willThrowException(new BrokenMailingRuleException($list, new \RuntimeException('boom')));
        $builder = new PostfixVirtualMapBuilder($repository, $resolver, new MailingDomains(['sauvabelin.ch'], []));

        $request = Request::create('/mailing-export/postfix-map', server: ['HTTP_X_AUTHORIZATION' => 'Bearer s3cret']);
        $this->assertSame(503, (new PostfixMapController($builder, new NullLogger(), 's3cret'))($request)->getStatusCode());

        $path = sys_get_temp_dir() . '/netbs-map-' . bin2hex(random_bytes(4));
        $tester = new CommandTester(new ExportPostfixMapCommand($builder, new Filesystem()));
        $this->assertSame(Command::FAILURE, $tester->execute(['--output' => $path]));
        $this->assertFileDoesNotExist($path);
    }

    /** @param BSUser[] $mailable */
    private function resolver(array $mailable): MailingTargetResolver
    {
        $users = $this->createMock(BSUserRepository::class);
        $users->method('findMailableWithMembre')->willReturn($mailable);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(BSUser::class)->willReturn($users);

        return new MailingTargetResolver($em, new NullLogger(), $this->fichierRuleEvaluator(), $this->fichierRuleValidatorWithoutEntities());
    }

    private function user(int $membreId, string $email): BSUser
    {
        $user = (new BSUser())->setEmail($email);
        $user->setMembre($this->membre($membreId));

        return $user;
    }

    private function ruleTarget(string $json): MailingTarget
    {
        $target = (new MailingTarget())->setType(MailingTarget::TYPE_RULE);
        $target->setTargetRuleJson($json);

        return $target;
    }

    private function brokenRule(): string
    {
        return Rule::blocks(new RuleGroup('and', [new RuleCondition('nope.block', [])]))->toJson();
    }

    private function list(int $id): MailingList
    {
        $list = (new MailingList())->setName('L' . $id)->setBaseAddress("l$id@sauvabelin.ch");
        $this->setEntityId($list, $id);

        return $list;
    }
}
