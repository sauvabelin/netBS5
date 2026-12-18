<?php

namespace App\Tests\Support;

use Doctrine\ORM\EntityManagerInterface;
use NetBS\CoreBundle\Rule\EntityTargets;
use NetBS\CoreBundle\Rule\RuleEvaluator;
use NetBS\CoreBundle\Rule\RuleValidator;
use NetBS\FichierBundle\Service\FichierConfig;
use NetBS\CoreBundle\Rule\RuleRegistry;
use NetBS\FichierBundle\Rule\AttributionSousGroupeContext;
use NetBS\FichierBundle\Rule\Block;
use NetBS\FichierBundle\Rule\MembreContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** A RuleEvaluator over the real Fichier contexts and blocks, without the container. */
trait RealRuleEngineTrait
{
    protected function fichierRuleEvaluator(?LoggerInterface $logger = null): RuleEvaluator
    {
        return new RuleEvaluator($this->fichierRuleRegistry(), $logger ?? new NullLogger());
    }

    /** A validator that sees no entity as existing: only for rules without entity references. */
    protected function fichierRuleValidatorWithoutEntities(): RuleValidator
    {
        return new RuleValidator($this->fichierRuleRegistry(), new EntityTargets(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(FichierConfig::class),
        ));
    }

    protected function fichierRuleRegistry(): RuleRegistry
    {
        return new RuleRegistry(
            [new MembreContext(), new AttributionSousGroupeContext()],
            [
                new Block\MembreAttributionGroupesBlock(), new Block\MembreFonctionPoidsBlock(),
                new Block\MembreFonctionsBlock(), new Block\MembreGroupeTypesBlock(),
                new Block\AttributionFonctionsBlock(), new Block\AttributionFonctionPoidsBlock(),
                new Block\AttributionGroupeTypesBlock(), new Block\AttributionProfondeurBlock(),
            ],
        );
    }
}
