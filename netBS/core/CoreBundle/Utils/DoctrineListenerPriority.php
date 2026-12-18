<?php

namespace NetBS\CoreBundle\Utils;

/**
 * Priorities for netBS Doctrine listeners.
 */
final class DoctrineListenerPriority
{
    /**
     * Runs before the gedmo (stof) listeners at priority 0, as these listeners
     * did when they were Doctrine subscribers.
     */
    public const BEFORE_GEDMO = 10;

    /**
     * AuditLogSubscriber's onFlush must run before CascadeSoftDeleteSubscriber's.
     */
    public const AUDIT_LOG_ON_FLUSH = self::BEFORE_GEDMO + 1;
}
