<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Integration;

use Hypervel\Support\Redactor;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;
use Sentry\State\Scope;

use function array_replace;
use function is_array;
use function method_exists;

class ExceptionContextIntegration implements IntegrationInterface
{
    public function __construct(private readonly Redactor $redactor)
    {
    }

    /**
     * Register the event processor that adds the exception context.
     */
    public function setupOnce(): void
    {
        Scope::addGlobalEventProcessor(static function (Event $event, ?EventHint $hint = null): Event {
            $self = SentrySdk::getCurrentHub()->getIntegration(self::class);

            if (! $self instanceof self) {
                return $event;
            }

            if ($hint === null || $hint->exception === null) {
                return $event;
            }

            if (! method_exists($hint->exception, 'context')) {
                return $event;
            }

            $context = $hint->exception->context();

            if (is_array($context)) {
                $event->setExtra(array_replace($event->getExtra(), ['exception_context' => $self->redactor->fields($context)]));
            }

            return $event;
        });
    }
}
