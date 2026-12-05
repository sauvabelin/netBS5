<?php

namespace Ovesco\FacturationBundle\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use NetBS\CoreBundle\Utils\DoctrineListenerPriority;
use Doctrine\ORM\Event\PostLoadEventArgs;
use NetBS\FichierBundle\Mapping\BaseFamille;
use NetBS\FichierBundle\Mapping\BaseMembre;
use NetBS\FichierBundle\Service\FichierConfig;
use Ovesco\FacturationBundle\Entity\Creance;
use Ovesco\FacturationBundle\Entity\Facture;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

#[AsDoctrineListener(event: Events::postLoad, priority: DoctrineListenerPriority::BEFORE_GEDMO)]
class DoctrineDebiteurSubscriber
{
    const MEMBRE    = 'membre';
    const FAMILLE   = 'famille';
    const GENITEUR  = 'geniteur';

    private $config;
    private LoggerInterface $logger;

    public function __construct(FichierConfig $config, ?LoggerInterface $logger = null)
    {
        $this->config   = $config;
        $this->logger   = $logger ?? new NullLogger();
    }

    public function postLoad(PostLoadEventArgs $args): void {

        $item       = $args->getObject();

        if(!$item instanceof Facture && !$item instanceof Creance)
            return;

        $data       = explode(':', $item->_getDebiteurId());
        $class      = $this->config->getGeniteurClass();
        if ($data[0] === self::MEMBRE) $class = $this->config->getMembreClass();
        else if ($data[0] === self::FAMILLE) $class = $this->config->getFamilleClass();

        $em             = $args->getObjectManager();
        // Debiteurs (Membre/Famille/Geniteur) use Gedmo SoftDeleteable, so a "deleted" debiteur
        // is hidden by the filter but its row still exists. Bypass the filter during lookup
        // so historical factures keep displaying their original debiteur even after deletion.
        $filters        = $em->getFilters();
        $filterEnabled  = $filters->isEnabled('softdeleteable');
        if ($filterEnabled) {
            $filters->disable('softdeleteable');
        }

        try {
            $debiteur = $em->find($class, $data[1]);
        } finally {
            if ($filterEnabled) {
                $filters->enable('softdeleteable');
            }
        }

        if ($debiteur === null) {
            // Safety net: if a debiteur was truly hard-deleted (or the filter was not registered),
            // leave the debiteur null rather than throwing — otherwise any page that eagerly
            // loads this entity (e.g. DynamicList hydration during menu rendering) breaks.
            $this->logger->warning('Debiteur introuvable for ' . get_class($item) . '#' . $item->getId() . ' (debiteurId=' . $item->_getDebiteurId() . ')');
            return;
        }
        $item->setDebiteur($debiteur);
    }

    /**
     * @param BaseMembre|BaseFamille $debiteur
     *
     * @return string
     */
    public static function createId($debiteur) {

        $str = self::GENITEUR;
        if ($debiteur instanceof BaseFamille) $str = self::FAMILLE;
        else if ($debiteur instanceof BaseMembre) $str = self::MEMBRE;

        return $str . ":" . $debiteur->getId();

    }
}
