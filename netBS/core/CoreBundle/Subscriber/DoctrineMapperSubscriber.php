<?php

namespace NetBS\CoreBundle\Subscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use NetBS\CoreBundle\Utils\DoctrineListenerPriority;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use NetBS\CoreBundle\Entity\DynamicList;
use NetBS\CoreBundle\Entity\ExportConfiguration;
use NetBS\CoreBundle\Entity\AuditLog;
use NetBS\CoreBundle\Entity\Notification;
use NetBS\CoreBundle\Entity\UserLog;
use NetBS\SecureBundle\Service\SecureConfig;

#[AsDoctrineListener(event: Events::loadClassMetadata, priority: DoctrineListenerPriority::BEFORE_GEDMO)]
class DoctrineMapperSubscriber
{
    protected $secureConfig;

    public function __construct(SecureConfig $secureConfig)
    {
        $this->secureConfig = $secureConfig;
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $eventArgs): void {

        switch($eventArgs->getClassMetadata()->getName()) {

            case DynamicList::class:
                $eventArgs->getClassMetadata()->mapManyToOne([
                    'fieldName'     => 'owner',
                    'targetEntity'  => $this->secureConfig->getUserClass(),
                ]);
                $eventArgs->getClassMetadata()->mapManyToMany([
                    'fieldName'     => 'shares',
                    'targetEntity'  => $this->secureConfig->getUserClass()
                ]);
                break;

            case ExportConfiguration::class:
                $eventArgs->getClassMetadata()->mapManyToOne([
                    'fieldName'     => 'user',
                    'targetEntity'  => $this->secureConfig->getUserClass()
                ]);
                break;
            case Notification::class:
            case UserLog::class:
            case AuditLog::class:
                $eventArgs->getClassMetadata()->mapManyToOne([
                    'fieldName'     => 'user',
                    'targetEntity'  => $this->secureConfig->getUserClass(),
                    'fetch'         => 'EAGER'
                ]);
                break;
            default:
                return;
        }
    }
}
