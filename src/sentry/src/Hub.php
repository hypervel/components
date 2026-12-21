<?php

declare(strict_types=1);

namespace Hypervel\Sentry;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\BootOnly;
use Psr\Log\NullLogger;
use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\Integration\IntegrationInterface;
use Sentry\MonitorConfig;
use Sentry\Profiling\ProfileChunk;
use Sentry\Profiling\Profiles;
use Sentry\Severity;
use Sentry\State\HubInterface;
use Sentry\State\Layer;
use Sentry\State\Scope;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Throwable;

use function array_key_last;
use function array_pop;
use function count;
use function is_float;
use function is_int;
use function mt_getrandmax;
use function mt_rand;
use function sprintf;

/**
 * The SDK's Hub with a layer stack per coroutine instead of per instance.
 *
 * Each coroutine starts from a copy of the baseline scope, and child coroutines inherit a
 * copy of their parent's stack. Compare this class with `Sentry\State\Hub` on every SDK update.
 */
class Hub implements HubInterface
{
    public const string CONTEXT_STACK_KEY = '__sentry.stack';

    public const string CONTEXT_LAST_EVENT_ID_KEY = '__sentry.last_event_id';

    protected Scope $scope;

    /**
     * Create a new Hub instance.
     */
    public function __construct(protected ?ClientInterface $client = null, ?Scope $scope = null)
    {
        $this->scope = $scope ?? new Scope;

        if ($client !== null) {
            Profiles::getInstance()->continuousProfiler()->onClientBound($client);
        }
    }

    /**
     * Get the client bound to the hub.
     */
    public function getClient(): ?ClientInterface
    {
        return $this->client;
    }

    /**
     * Bind a new client to the hub.
     *
     * On the shared Hub, per-request use races across coroutines, and existing
     * coroutine layer stacks may already hold the previous client.
     */
    #[BootOnly(whenShared: true)]
    public function bindClient(ClientInterface $client): void
    {
        $this->client = $client;
        Profiles::getInstance()->continuousProfiler()->onClientBound($client);
    }

    /**
     * Get the ID of the last event captured in the current coroutine.
     */
    public function getLastEventId(): ?EventId
    {
        return CoroutineContext::get(static::CONTEXT_LAST_EVENT_ID_KEY);
    }

    /**
     * Push a copy of the current scope onto the current coroutine's stack.
     */
    public function pushScope(): Scope
    {
        $clonedScope = clone $this->getScope();
        $layers = $this->getStack();
        $layers[] = new Layer($this->getClient(), $clonedScope);
        CoroutineContext::set(static::CONTEXT_STACK_KEY, $layers);

        return $clonedScope;
    }

    /**
     * Remove the most recently pushed scope from the current coroutine's stack.
     */
    public function popScope(): bool
    {
        $currentLayers = $this->getStack();

        if (count($currentLayers) === 1) {
            return false; // Cannot pop the last scope, as it would leave no layers in the stack
        }

        array_pop($currentLayers);
        CoroutineContext::set(static::CONTEXT_STACK_KEY, $currentLayers);

        return true;
    }

    /**
     * Capture a message event and send it to Sentry.
     */
    public function captureMessage(string $message, ?Severity $level = null, ?EventHint $hint = null): ?EventId
    {
        $client = $this->getClient();

        if ($client !== null) {
            return CoroutineContext::set(
                static::CONTEXT_LAST_EVENT_ID_KEY,
                $client->captureMessage($message, $level, $this->getScope(), $hint)
            );
        }

        return null;
    }

    /**
     * Capture an exception event and send it to Sentry.
     */
    public function captureException(Throwable $exception, ?EventHint $hint = null): ?EventId
    {
        $client = $this->getClient();

        if ($client !== null) {
            return CoroutineContext::set(
                static::CONTEXT_LAST_EVENT_ID_KEY,
                $client->captureException($exception, $this->getScope(), $hint)
            );
        }

        return null;
    }

    /**
     * Capture a new event using the provided data.
     */
    public function captureEvent(Event $event, ?EventHint $hint = null): ?EventId
    {
        $client = $this->getClient();

        if ($client !== null) {
            return CoroutineContext::set(
                static::CONTEXT_LAST_EVENT_ID_KEY,
                $client->captureEvent($event, $hint, $this->getScope())
            );
        }

        return null;
    }

    /**
     * Capture an event for the last error that occurred.
     */
    public function captureLastError(?EventHint $hint = null): ?EventId
    {
        $client = $this->getClient();

        if ($client !== null) {
            return CoroutineContext::set(static::CONTEXT_LAST_EVENT_ID_KEY, $client->captureLastError($this->getScope(), $hint));
        }

        return null;
    }

    /**
     * Record a breadcrumb that will be attached to future events.
     */
    public function addBreadcrumb(Breadcrumb $breadcrumb): bool
    {
        $client = $this->getClient();

        if ($client === null) {
            return false;
        }

        $options = $client->getOptions();
        $beforeBreadcrumbCallback = $options->getBeforeBreadcrumbCallback();
        $maxBreadcrumbs = $options->getMaxBreadcrumbs();

        if ($maxBreadcrumbs <= 0) {
            return false;
        }

        try {
            $breadcrumb = $beforeBreadcrumbCallback($breadcrumb);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $options->getLoggerOrNullLogger()->error(sprintf('The "before_breadcrumb" callback failed with exception: "%s".', $exception->getMessage()));

            return false;
        }

        if ($breadcrumb !== null) {
            $this->getScope()->addBreadcrumb($breadcrumb, $maxBreadcrumbs);
        }

        return $breadcrumb !== null;
    }

    /**
     * Add an attachment to the current scope.
     */
    public function addAttachment(Attachment $attachment): bool
    {
        if ($this->getClient() === null) {
            return false;
        }

        $this->getScope()->addAttachment($attachment);

        return true;
    }

    /**
     * Pass the current scope to the callback, or the baseline scope before the application boots.
     */
    public function configureScope(callable $callback): void
    {
        $container = Container::getInstance();

        if ($container instanceof Application && $container->isBooted()) {
            $callback($this->getScope());

            return;
        }

        $callback($this->scope);
    }

    /**
     * Start a new transaction and decide whether it is sampled and profiled.
     *
     * @param array<string, mixed> $customSamplingContext Additional context that will be passed to the
     *                                                    {@see SamplingContext}
     */
    public function startTransaction(TransactionContext $context, array $customSamplingContext = []): Transaction
    {
        $transaction = new Transaction($context, $this);
        $client = $this->getClient();
        $options = $client !== null ? $client->getOptions() : null;
        $logger = $options !== null ? $options->getLoggerOrNullLogger() : new NullLogger;

        if ($options === null || ! $options->isTracingEnabled()) {
            $transaction->setSampled(false);

            $logger->warning(
                sprintf(
                    'Transaction [%s] was started but tracing is not enabled.',
                    (string) $transaction->getTraceId()
                ),
                ['context' => $context]
            );

            if ($options?->getProfileLifecycle() === 'trace') {
                $logger->warning('The "profile_lifecycle" option is set to "trace" but tracing is not enabled, so no profiles will be collected.');
            }

            return $transaction;
        }

        $samplingContext = SamplingContext::getDefault($context);
        $samplingContext->setAdditionalContext($customSamplingContext);

        $sampleSource = 'context';
        $sampleRand = $context->getMetadata()->getSampleRand();

        if ($transaction->getSampled() === null) {
            $tracesSampler = $options->getTracesSampler();

            if ($tracesSampler !== null) {
                try {
                    $sampleRate = $tracesSampler($samplingContext);
                    $sampleSource = 'config:traces_sampler';
                } catch (Throwable $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(sprintf('The "traces_sampler" callback failed with exception: "%s".', $exception->getMessage()));
                    $sampleRate = $options->getTracesSampleRate() ?? 0;
                    $sampleSource = 'config:traces_sampler_error_fallback';
                }
            } else {
                $parentSampleRate = $context->getMetadata()->getParentSamplingRate();
                if ($parentSampleRate !== null) {
                    $sampleRate = $parentSampleRate;
                    $sampleSource = 'parent:sample_rate';
                } else {
                    $sampleRate = $this->getSampleRate(
                        $samplingContext->getParentSampled(),
                        $options->getTracesSampleRate() ?? 0
                    );
                    $sampleSource = $samplingContext->getParentSampled() !== null
                        ? 'parent:sampling_decision'
                        : 'config:traces_sample_rate';
                }
            }

            if (! $this->isValidSampleRate($sampleRate)) {
                $transaction->setSampled(false);

                $logger->warning(
                    sprintf(
                        'Transaction [%s] was started but not sampled because sample rate (decided by %s) is invalid.',
                        (string) $transaction->getTraceId(),
                        $sampleSource
                    ),
                    ['context' => $context]
                );

                return $transaction;
            }

            $transaction->getMetadata()->setSamplingRate($sampleRate);

            // Always overwrite the sample_rate in the DSC
            $dynamicSamplingContext = $context->getMetadata()->getDynamicSamplingContext();
            if ($dynamicSamplingContext !== null) {
                $dynamicSamplingContext->set('sample_rate', (string) $sampleRate, true);
            }

            if ($sampleRate === 0.0) {
                $transaction->setSampled(false);

                $logger->info(
                    sprintf(
                        'Transaction [%s] was started but not sampled because sample rate (decided by %s) is %s.',
                        (string) $transaction->getTraceId(),
                        $sampleSource,
                        $sampleRate
                    ),
                    ['context' => $context]
                );

                return $transaction;
            }

            $transaction->setSampled($sampleRand < $sampleRate);
        }

        if (! $transaction->getSampled()) {
            $logger->info(
                sprintf(
                    'Transaction [%s] was started but not sampled, decided by %s.',
                    (string) $transaction->getTraceId(),
                    $sampleSource
                ),
                ['context' => $context]
            );

            return $transaction;
        }

        $logger->info(
            sprintf(
                'Transaction [%s] was started and sampled, decided by %s.',
                (string) $transaction->getTraceId(),
                $sampleSource
            ),
            ['context' => $context]
        );

        $transaction->initSpanRecorder();

        if ($options->getProfileLifecycle() === 'trace') {
            $continuousProfiler = Profiles::getInstance()->continuousProfiler();
            $continuousProfiler->startForRootSpan((string) $transaction->getSpanId());

            $profilerId = $continuousProfiler->getProfilerId();

            // Backfill profiling data because the profiler was started after the transaction.
            if ($profilerId !== null) {
                $transaction->setData([
                    'thread.id' => ProfileChunk::THREAD_ID,
                    'thread.name' => ProfileChunk::THREAD_NAME,
                    'profiler_id' => $profilerId,
                ]);
            }
        }

        try {
            $profilesSampleSource = 'config:profiles_sample_rate';
            $profilesSampler = $options->getProfilesSampler();

            if ($profilesSampler !== null) {
                try {
                    $profilesSampleRate = $profilesSampler($samplingContext);
                    $profilesSampleSource = 'config:profiles_sampler';
                } catch (Throwable $exception) {
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(sprintf('The "profiles_sampler" callback failed with exception: "%s".', $exception->getMessage()));
                    $profilesSampleRate = $options->getProfilesSampleRate() ?? 0;
                    $profilesSampleSource = 'config:profiles_sampler_error_fallback';
                }
            } else {
                $profilesSampleRate = $options->getProfilesSampleRate();
            }

            if ($profilesSampleRate === null) {
                $logger->info(
                    sprintf(
                        'Transaction [%s] is not profiling because neither `profiles_sample_rate` nor `profiles_sampler` option is set.',
                        (string) $transaction->getTraceId()
                    )
                );
            } elseif (! $this->isValidSampleRate($profilesSampleRate)) {
                $logger->warning(sprintf(
                    'Transaction [%s] is not profiling because profile sample rate (decided by %s) is invalid.',
                    (string) $transaction->getTraceId(),
                    $profilesSampleSource,
                ));
            } elseif ($this->sample($profilesSampleRate)) {
                $logger->info(
                    sprintf(
                        'Transaction [%s] started profiling because it was sampled.',
                        (string) $transaction->getTraceId()
                    )
                );

                try {
                    $transaction->initProfiler()->start();
                } catch (Throwable $exception) {
                    $transaction->detachProfiler();
                    if (Coroutine::causedByCancellation($exception)) {
                        throw $exception;
                    }

                    $logger->error(sprintf('Failed to start the profiler. Reason: "%s".', $exception->getMessage()), ['exception' => $exception]);
                }
            } else {
                $logger->info(
                    sprintf(
                        'Transaction [%s] is not profiling because it was not sampled.',
                        (string) $transaction->getTraceId()
                    )
                );
            }

            return $transaction;
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                // The transaction is not returned to be finished, so its root span must not keep the profiler running.
                Profiles::getInstance()->continuousProfiler()->stopForRootSpan((string) $transaction->getSpanId());
            }
        }
    }

    /**
     * Get the transaction on the current scope.
     */
    public function getTransaction(): ?Transaction
    {
        return $this->getScope()->getTransaction();
    }

    /**
     * Set the span on the current scope.
     */
    public function setSpan(?Span $span): HubInterface
    {
        $this->getScope()->setSpan($span);

        return $this;
    }

    /**
     * Get the span on the current scope.
     */
    public function getSpan(): ?Span
    {
        return $this->getScope()->getSpan();
    }

    /**
     * Run the callback with a new scope that is removed afterwards.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template T
     *
     * @param callable(Scope): T $callback
     * @return T
     */
    public function withScope(callable $callback): mixed
    {
        $scope = $this->pushScope();

        try {
            return $callback($scope);
        } finally {
            $this->popScope();
        }
    }

    /**
     * Capture a check-in.
     *
     * @param null|float|int $duration
     */
    public function captureCheckIn(
        string $slug,
        CheckInStatus $status,
        mixed $duration = null,
        ?MonitorConfig $monitorConfig = null,
        ?string $checkInId = null
    ): ?string {
        $client = $this->getClient();

        if ($client === null) {
            return null;
        }

        $options = $client->getOptions();
        $event = Event::createCheckIn();
        $checkIn = new CheckIn(
            $slug,
            $status,
            $checkInId,
            $options->getRelease(),
            $options->getEnvironment(),
            $duration,
            $monitorConfig
        );
        $event->setCheckIn($checkIn);
        $this->captureEvent($event);

        return $checkIn->getId();
    }

    /**
     * Get the client's integration with the given class name.
     *
     * @TODO Remove repeated generic tags once PHPStan correctly inherits method templates.
     * @template T of IntegrationInterface
     *
     * @param class-string<T> $className
     * @return null|T
     */
    public function getIntegration(string $className): ?IntegrationInterface
    {
        $client = $this->getClient();

        return $client?->getIntegration($className);
    }

    /**
     * Get the scope at the top of the current coroutine's stack.
     */
    protected function getScope(): Scope
    {
        return $this->getStackTop()->getScope();
    }

    /**
     * Get the topmost client/layer pair in the stack.
     */
    private function getStackTop(): Layer
    {
        $stack = $this->getStack();

        return $stack[array_key_last($stack)];
    }

    /**
     * Get the current coroutine's initialized layer stack.
     *
     * @return list<Layer>
     */
    private function getStack(): array
    {
        $stack = CoroutineContext::get(static::CONTEXT_STACK_KEY);

        if ($stack !== null) {
            return $stack;
        }

        return CoroutineContext::set(static::CONTEXT_STACK_KEY, [new Layer(
            $this->getClient(),
            clone $this->scope,
        )]);
    }

    /**
     * Determine whether a random draw falls within the given sample rate.
     */
    private function sample(mixed $sampleRate): bool
    {
        if ($sampleRate === 0.0 || $sampleRate === null) {
            return false;
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        return mt_rand(0, mt_getrandmax() - 1) / mt_getrandmax() < $sampleRate;
    }

    /**
     * Determine if the given sample rate is a number between 0 and 1.
     */
    private function isValidSampleRate(mixed $sampleRate): bool
    {
        if (! is_float($sampleRate) && ! is_int($sampleRate)) {
            return false;
        }

        if ($sampleRate < 0 || $sampleRate > 1) {
            return false;
        }

        return true;
    }

    /**
     * Get the sample rate from the parent's sampling decision, or the fallback rate without one.
     */
    private function getSampleRate(?bool $hasParentBeenSampled, float $fallbackSampleRate): float
    {
        if ($hasParentBeenSampled === true) {
            return 1.0;
        }

        if ($hasParentBeenSampled === false) {
            return 0.0;
        }

        return $fallbackSampleRate;
    }
}
