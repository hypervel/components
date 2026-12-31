<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Integration;

use Hypervel\Log\Context\Repository;
use Hypervel\Support\Redactor;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventType;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;
use Sentry\State\Scope;

use function in_array;

/**
 * Adds log context data to Sentry events.
 */
class HypervelContextIntegration implements IntegrationInterface
{
    public function __construct(private readonly Redactor $redactor)
    {
    }

    /**
     * Register the event processor that adds the context data.
     */
    public function setupOnce(): void
    {
        Scope::addGlobalEventProcessor(static function (Event $event, ?EventHint $hint = null): Event {
            $self = SentrySdk::getCurrentHub()->getIntegration(self::class);

            if (! $self instanceof self) {
                return $event;
            }

            if (! in_array($event->getType(), [EventType::event(), EventType::transaction()], true)) {
                return $event;
            }

            if (Repository::hasInstance()) {
                $event->setContext('hypervel', $self->redactor->fields(Repository::getInstance()->all()));
            }

            return $event;
        });
    }
}
