<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\NullStore;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Configured;
use RuntimeException;
use Throwable;

use function str_replace;
use function uniqid;

final class CacheStoreIsReachable extends Diagnostic
{
    public string $name = 'Cache connects';

    public string $group = 'cache';

    public function __construct(
        private readonly Configured $configured,
        private readonly CacheManager $cache,
        private readonly EnvironmentMode $mode,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'unreachable' => Message::make(
                summary: 'The application cannot use the {role} cache store{store}.',
                remediation: 'Check CACHE_STORE, CACHE_COORDINATION_STORE and the backing services.',
            )->link(Link::docs('cache', 'configuration')),
            'reachable' => 'The application can use the default and coordination stores.',
            'disabled' => 'The default cache is disabled. The coordination store is reachable.',
        ];
    }

    public function check(): DiagnosticResult
    {
        $role = 'default';
        $store = $this->configured->string('cache.default');

        try {
            $default = $this->cache->store();
            $disabled = $default->getStore() instanceof NullStore;
            if (! $disabled) {
                $this->probe($default);
            }

            $role = 'coordination';
            $store = $this->configured->string('cache.coordination_store');
            $coordination = $this->cache->coordinationStore();
            if ($coordination->getStore() instanceof WorkerArrayStore && $this->mode->isProduction()) {
                throw new RuntimeException('The worker-array store only coordinates one process. Select a shared store for production.');
            }

            if ($coordination !== $default) {
                $this->probe($coordination);
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $this->fail('unreachable', ['role' => $role, 'store' => $store === null || $store === '' ? '' : " [{$store}]"])->withDetails($exception->getMessage());
        }

        return $disabled ? $this->skip('disabled') : $this->pass('reachable');
    }

    private function probe(Repository $repository): void
    {
        $key = $this->key();
        $failure = null;

        try {
            $repository->put($key, true, 10);

            if ($repository->get($key) !== true) {
                throw new RuntimeException('The cache store did not return the probe value.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            try {
                $repository->forget($key);
            } catch (Throwable $exception) {
                $failure = Coroutine::preferCancellation($failure, $exception);
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        if ($repository->supportsLocks()) {
            $lock = $repository->lock($key, 10);
            if (! $lock->acquire() || ! $lock->release()) {
                throw new RuntimeException('The cache store could not acquire and release the probe lock.');
            }
        }
    }

    /**
     * Get a temporary cache key.
     */
    private function key(): string
    {
        return 'hypervel-doctor:' . str_replace('.', '', uniqid('', true));
    }
}
