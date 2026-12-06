<?php

declare(strict_types=1);

namespace Hypervel\Log\Listeners;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Security\SecurityEvent;
use Hypervel\Log\LogManager;

class LogSecurityEvent
{
    /**
     * Create a new security event logger.
     */
    public function __construct(
        protected LogManager $log,
        protected Repository $config,
    ) {
    }

    /**
     * Handle a security event.
     */
    public function handle(SecurityEvent $event): void
    {
        $this->log->channel($this->config->nullableString('logging.security_channel', null))->log(
            $event->severity()->toPsrLogLevel(),
            $event->message(),
            ['security_event' => $event::class] + $event->logContext(),
        );
    }
}
