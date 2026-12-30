<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features;

use Hypervel\Cache\Events\CacheEvent;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgetFailed;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\Events\KeyRetrievalFailed;
use Hypervel\Cache\Events\KeyWriteFailed;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\ManyKeysRetrievalFailed;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\Events\WritingManyKeys;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Contracts\Session\Session;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\Events\CommandExecuted;
use Hypervel\Redis\Events\CommandFailed;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Sentry\Features\Concerns\ResolvesEventOrigin;
use Hypervel\Sentry\Features\Concerns\TracksPushedScopesAndSpans;
use Hypervel\Sentry\Features\Concerns\WorksWithSpans;
use Hypervel\Sentry\Http\HypervelRequestFetcher;
use Hypervel\Sentry\Integration;
use Sentry\Breadcrumb;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Throwable;

use function array_key_last;
use function array_merge;
use function array_pop;
use function array_unique;
use function count;
use function implode;
use function is_array;
use function is_string;
use function microtime;
use function strtoupper;

class CacheIntegration extends Feature
{
    use WorksWithSpans;
    use TracksPushedScopesAndSpans;
    use ResolvesEventOrigin;

    private const string FEATURE_KEY = 'cache';

    private const string SESSION_KEY_RESOLUTION_CONTEXT_KEY = '__sentry.session_key.resolving';

    private const string SESSION_KEY_PLACEHOLDER = '{sessionKey}';

    private bool $explicitGranularQueryData = false;

    /**
     * Indicates whether to attempt to detect the session key when running in the console.
     *
     * Setting this mutates the shared feature instance for the worker lifetime.
     *
     * @internal this is mainly intended for testing purposes
     */
    public bool $detectSessionKeyOnConsole = false;

    /**
     * Indicate if the feature is applicable to the current environment.
     */
    public function isApplicable(): bool
    {
        return $this->isTracingFeatureEnabled('redis_commands', false)
            || $this->isTracingFeatureEnabled(self::FEATURE_KEY)
            || $this->isBreadcrumbFeatureEnabled(self::FEATURE_KEY);
    }

    /**
     * Set up the feature in the environment.
     */
    public function onBoot(): void
    {
        $collection = $this->getUserConfig()['data_collection'] ?? null;
        // The SDK defaults database_query_data to true even for unrelated granular settings.
        $this->explicitGranularQueryData = is_array($collection) && ($collection['database_query_data'] ?? false) === true;

        /** @var Dispatcher $dispatcher */
        $dispatcher = $this->container->make('events');

        if ($this->isBreadcrumbFeatureEnabled(self::FEATURE_KEY)) {
            $dispatcher->listen([
                CacheHit::class,
                CacheMissed::class,
                KeyWritten::class,
                KeyForgotten::class,
            ], [$this, 'handleCacheEventsForBreadcrumbs']);
        }

        if ($this->isTracingFeatureEnabled(self::FEATURE_KEY)) {
            $dispatcher->listen([
                RetrievingKey::class,
                RetrievingManyKeys::class,
                CacheHit::class,
                CacheMissed::class,
                KeyRetrievalFailed::class,
                ManyKeysRetrievalFailed::class,

                WritingKey::class,
                WritingManyKeys::class,
                KeyWritten::class,
                KeyWriteFailed::class,

                ForgettingKey::class,
                KeyForgotten::class,
                KeyForgetFailed::class,
            ], [$this, 'handleCacheEventsForTracing']);
        }

        if ($this->isTracingFeatureEnabled('redis_commands', false)) {
            $dispatcher->listen([CommandExecuted::class, CommandFailed::class], [$this, 'handleRedisCommands']);

            // Enabled directly because an afterResolving() callback never runs for a manager resolved before Sentry boots
            $this->container->make(RedisFactory::class)->enableEvents();
        }
    }

    /**
     * Record a breadcrumb for the given cache event.
     */
    public function handleCacheEventsForBreadcrumbs(CacheEvent $event): void
    {
        $message = match (true) {
            $event instanceof KeyWritten => 'Written',
            $event instanceof KeyForgotten => 'Forgotten',
            $event instanceof CacheMissed => 'Missed',
            $event instanceof CacheHit => 'Read',
            default => null,
        };

        if ($message === null) {
            return;
        }

        $metadata = [];
        if ($this->shouldCollectCacheData()) {
            $sessionKey = $this->getSessionKey();
            $message .= ': ' . ($event->key === $sessionKey ? self::SESSION_KEY_PLACEHOLDER : $event->key);
            if ($event->tags !== []) {
                $metadata['tags'] = $this->maskSessionKeys($event->tags, $sessionKey);
            }
        }

        Integration::addBreadcrumb(
            new Breadcrumb(
                Breadcrumb::LEVEL_INFO,
                Breadcrumb::TYPE_DEFAULT,
                'cache',
                $message,
                $metadata,
            )
        );
    }

    /**
     * Record a span for the given cache event.
     */
    public function handleCacheEventsForTracing(CacheEvent $event): void
    {
        if ($this->maybeHandleCacheEventAsEndOfSpan($event)) {
            return;
        }

        $this->withParentSpanIfSampled(function (Span $parentSpan) use ($event): void {
            $operation = match (true) {
                $event instanceof RetrievingKey, $event instanceof RetrievingManyKeys => 'cache.get',
                $event instanceof WritingKey, $event instanceof WritingManyKeys => 'cache.put',
                $event instanceof ForgettingKey => 'cache.remove',
                default => null,
            };

            if ($operation === null) {
                return;
            }

            $context = SpanContext::make()->setOp($operation)->setOrigin('auto.cache');
            $keys = $event instanceof RetrievingManyKeys || $event instanceof WritingManyKeys ? $event->keys : null;
            $data = [];
            if ($this->shouldCollectCacheData()) {
                $displayKeys = $this->maskSessionKeys($keys ?? [$event->key], $this->getSessionKey());
                $data['cache.key'] = $displayKeys;
                $context->setDescription(implode(', ', $displayKeys));
            }

            if (($event instanceof WritingKey || $event instanceof WritingManyKeys) && $event->seconds !== null) {
                $data['cache.ttl'] = $event->seconds;
            }

            $this->pushSpan($parentSpan->startChild($context->setData($data)));
            FeatureState::current()->cacheRemainingEvents[] = $keys === null || count($keys) === 1
                ? null
                : ($event instanceof RetrievingManyKeys ? count(array_unique($keys)) : count($keys));
        });
    }

    /**
     * Record a span for the given executed or failed Redis command.
     */
    public function handleRedisCommands(CommandExecuted|CommandFailed $event): void
    {
        $parentSpan = SentrySdk::getCurrentHub()->getSpan();

        // If there is no sampled span there is no need to handle the event
        if ($parentSpan === null || ! $parentSpan->getSampled()) {
            return;
        }

        $finishedAt = microtime(true);
        $context = SpanContext::make()
            ->setOp('db.redis')
            ->setOrigin('auto.cache.redis')
            ->setDescription(strtoupper($event->command))
            ->setStartTimestamp($finishedAt - $event->time / 1000)
            ->setEndTimestamp($finishedAt);

        $data = [
            'coroutine.id' => Coroutine::id(),
            'db.system' => 'redis',
            'db.redis.connection' => $event->connectionName,
            'db.redis.database_index' => $event->connection->selectedDatabase(),
        ];

        $pool = $this->container->make(PoolManager::class)->getPools()[$event->connectionName] ?? null;

        if ($pool !== null) {
            $options = $pool->getOptions();
            $data += [
                'db.redis.pool.name' => $event->connectionName,
                'db.redis.pool.max' => $options->maxConnections,
                'db.redis.pool.max_idle_time' => $options->maxIdleTime,
                'db.redis.pool.managed' => $pool->getManagedCount(),
                'db.redis.pool.borrowed' => $pool->getBorrowedCount(),
                'db.redis.pool.idle' => $pool->getIdleCount(),
                'db.redis.pool.waiting' => $pool->getWaitingCount(),
            ];
        }

        $collectData = $this->shouldCollectCacheData();
        if ($event instanceof CommandFailed) {
            $context->setStatus(SpanStatus::internalError());
            $data['db.redis.error'] = $collectData ? $event->exception->getMessage() : $event->exception::class;
        }

        if ($collectData) {
            $data['db.redis.parameters'] = $this->maskSessionKeys($event->parameters, $this->getSessionKey());
        }

        if ($this->isTracingFeatureEnabled('redis_origin')) {
            $commandOrigin = $this->resolveEventOrigin();

            if ($commandOrigin !== null) {
                $data = array_merge($data, $commandOrigin);
            }
        }

        $context->setData($data);

        $parentSpan->startChild($context);
    }

    /**
     * Finish the span started for the given cache event, if the event ends one.
     */
    protected function maybeHandleCacheEventAsEndOfSpan(CacheEvent $event): bool
    {
        // End of span for RetrievingKey and RetrievingManyKeys events
        if ($event instanceof CacheHit
            || $event instanceof CacheMissed
            || $event instanceof KeyRetrievalFailed
            || $event instanceof ManyKeysRetrievalFailed) {
            $failed = $event instanceof KeyRetrievalFailed || $event instanceof ManyKeysRetrievalFailed;
            $this->finishCacheSpan(
                $failed ? SpanStatus::internalError() : SpanStatus::ok(),
                $event instanceof ManyKeysRetrievalFailed,
                $failed ? null : $event instanceof CacheHit,
            );

            return true;
        }

        // End of span for WritingKey and WritingManyKeys events
        if ($event instanceof KeyWritten || $event instanceof KeyWriteFailed) {
            $finishedSpan = $this->finishCacheSpan(
                $event instanceof KeyWritten ? SpanStatus::ok() : SpanStatus::internalError()
            );

            $finishedSpan?->setData([
                'cache.success' => $event instanceof KeyWritten,
            ]);

            return true;
        }

        // End of span for ForgettingKey event
        if ($event instanceof KeyForgotten || $event instanceof KeyForgetFailed) {
            $this->finishCacheSpan(
                $event instanceof KeyForgotten
                    ? SpanStatus::ok()
                    : ($event->exception === null ? null : SpanStatus::internalError())
            );

            return true;
        }

        return false;
    }

    /**
     * Finish the cache span after its last key result or a whole-operation failure.
     */
    private function finishCacheSpan(?SpanStatus $status, bool $failedOperation = false, ?bool $hit = null): ?Span
    {
        // If a cache listener throws and its caller continues, tracing may remain
        // inaccurate until coroutine cleanup. We accept this request-local limitation
        // rather than add cache lifecycle hooks or AOP solely for that case.
        $state = FeatureState::existing();

        if ($state === null || $state->cacheRemainingEvents === []) {
            return null;
        }

        $index = array_key_last($state->cacheRemainingEvents);

        $singleKey = $state->cacheRemainingEvents[$index] === null;
        if (! $singleKey && ! $failedOperation && --$state->cacheRemainingEvents[$index] > 0) {
            return null;
        }

        array_pop($state->cacheRemainingEvents);

        $span = $this->maybeFinishSpan($status);
        if ($singleKey && $hit !== null) {
            $span?->setData(['cache.hit' => $hit]);
        }

        return $span;
    }

    private function shouldCollectCacheData(): bool
    {
        $options = SentrySdk::getCurrentHub()->getClient()?->getOptions();
        $collection = $options?->getDataCollection();

        return $collection === null
            ? $options?->shouldSendDefaultPii() ?? false
            : $this->explicitGranularQueryData && $collection->shouldCollectDatabaseQueryData();
    }

    /**
     * Retrieve the current session key if available.
     */
    private function getSessionKey(): ?string
    {
        try {
            // Avoid opening a session store for console commands.
            if (! $this->detectSessionKeyOnConsole && $this->container instanceof Application && $this->container->runningInConsole()) {
                return null;
            }

            if ($this->container->resolved('session.store')) {
                return $this->resolveSessionStoreKey();
            }

            $sessionKey = $this->getSessionKeyFromCurrentRequest();

            if ($sessionKey !== null) {
                return $sessionKey;
            }

            // Constructing the session store can run cache operations that need the session key again
            if (CoroutineContext::get(self::SESSION_KEY_RESOLUTION_CONTEXT_KEY, false) === true) {
                return null;
            }

            CoroutineContext::set(self::SESSION_KEY_RESOLUTION_CONTEXT_KEY, true);

            try {
                return $this->resolveSessionStoreKey();
            } finally {
                CoroutineContext::forget(self::SESSION_KEY_RESOLUTION_CONTEXT_KEY);
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // Telemetry must not make cache access depend on session availability.
            return null;
        }
    }

    /**
     * Retrieve the session key from the current request cookie if available.
     */
    private function getSessionKeyFromCurrentRequest(): ?string
    {
        $request = HypervelRequestFetcher::currentRequest();

        if ($request === null) {
            return null;
        }

        $sessionKey = $request->cookies->get($this->container->make('config')->string('session.cookie'));

        return is_string($sessionKey) && $sessionKey !== '' ? $sessionKey : null;
    }

    /**
     * Retrieve the session key from the session store.
     */
    private function resolveSessionStoreKey(): string
    {
        /** @var Session $sessionStore */
        $sessionStore = $this->container->make('session.store');

        return $sessionStore->getId();
    }

    /**
     * Redis accepts key lists and key/value maps as individual arguments.
     *
     * @param array<array-key, mixed> $values
     * @return ($values is list<string> ? list<string> : array<array-key, mixed>)
     */
    private function maskSessionKeys(array $values, ?string $sessionKey): array
    {
        if ($sessionKey === null) {
            return $values;
        }

        foreach ($values as $index => $value) {
            if ($value === $sessionKey) {
                $values[$index] = self::SESSION_KEY_PLACEHOLDER;
            } elseif (is_array($value)) {
                foreach ($value as $key => $item) {
                    if ($key === $sessionKey) {
                        unset($value[$key]);
                        $key = self::SESSION_KEY_PLACEHOLDER;
                        $value[$key] = $item;
                    }
                    if ($item === $sessionKey) {
                        $value[$key] = self::SESSION_KEY_PLACEHOLDER;
                    }
                }
                $values[$index] = $value;
            }
        }

        return $values;
    }
}
