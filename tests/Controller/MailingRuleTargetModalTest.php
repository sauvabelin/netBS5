<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\UserFactoryTrait;
use Doctrine\ORM\EntityManagerInterface;
use Iacopo\MailingBundle\Entity\MailingList;
use Iacopo\MailingBundle\Entity\MailingTarget;
use NetBS\CoreBundle\Rule\Rule;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Rule recipients are created and edited through their own modal. */
final class MailingRuleTargetModalTest extends WebTestCase
{
    use UserFactoryTrait;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ?int $listId = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
    }

    protected function tearDown(): void
    {
        if ($this->listId !== null && ($list = $this->em->find(MailingList::class, $this->listId))) {
            $this->em->remove($list);
            $this->em->flush();
        }
        $this->em->createQuery('DELETE FROM App\\Entity\\BSUser u WHERE u.username = :u')
            ->setParameter('u', 'mailing-rule-admin')->execute();
        parent::tearDown();
    }

    public function test_rule_target_is_created_then_edited_through_the_modal(): void
    {
        $admin = $this->persistUser($this->client, 'mailing-rule-admin', roles: ['ROLE_USER', 'ROLE_ADMIN']);
        $this->client->loginUser($admin, 'netbs');

        $list = (new MailingList())->setName('Règle test')->setBaseAddress('rule-modal-test@sauvabelin.ch');
        $this->em->persist($list);
        $this->em->flush();
        $this->listId = $list->getId();

        $first = Rule::expert('membre.getId() > 0')->toJson();
        $this->submitModal('/netBS/mailing/' . $this->listId . '/target/rule/add', $first);

        $target = $this->ruleTarget();
        $this->assertNotNull($target);
        $this->assertSame($first, $target->getTargetRuleJson());

        $second = Rule::expert('membre.getId() > 1')->toJson();
        $this->submitModal('/netBS/mailing/target/' . $target->getId() . '/rule', $second);

        $this->em->clear();
        $edited = $this->ruleTarget();
        $this->assertSame($target->getId(), $edited->getId());
        $this->assertSame($second, $edited->getTargetRuleJson());
    }

    private function submitModal(string $url, string $ruleJson): void
    {
        $crawler = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        $form['mailing_rule_target[targetRuleJson]'] = $ruleJson;
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
    }

    private function ruleTarget(): ?MailingTarget
    {
        return $this->em->getRepository(MailingTarget::class)->findOneBy([
            'mailingList' => $this->listId,
            'type' => MailingTarget::TYPE_RULE,
        ]);
    }
}
