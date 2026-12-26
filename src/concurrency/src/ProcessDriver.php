<?php

declare(strict_types=1);

namespace Hypervel\Concurrency;

use Carbon\CarbonInterval;
use Closure;
use Exception;
use Hypervel\Console\Application;
use Hypervel\Container\Container;
use Hypervel\Contracts\Concurrency\Driver;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Process\Factory as ProcessFactory;
use Hypervel\Process\Pool;
use Hypervel\Support\Arr;
use Hypervel\Support\Defer\DeferredCallback;
use Laravel\SerializableClosure\SerializableClosure;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function array_keys;
use function base64_encode;
use function bin2hex;
use function Hypervel\Support\defer;
use function random_bytes;
use function serialize;

/**
 * @phpstan-import-type ResultEnvelope from SerializedClosureResult
 */
class ProcessDriver implements Driver
{
    /**
     * Create a new process based concurrency driver.
     */
    public function __construct(
        protected ProcessFactory $processFactory
    ) {
    }

    /**
     * Run the given tasks concurrently and return an array containing the results.
     *
     * @throws Throwable
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        $command = Application::formatCommandString('invoke-serialized-closure');

        $wrapped = Arr::wrap($tasks);
        $envelopeKeys = [];

        $results = $this->processFactory->pool(function (Pool $pool) use ($wrapped, $command, $timeout, &$envelopeKeys) {
            foreach ($wrapped as $key => $task) {
                $envelopeKeys[$key] = bin2hex(random_bytes(32));

                $process = $pool->as((string) $key)->path(base_path())->env([
                    SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE => $envelopeKeys[$key],
                    '__HYPERVEL_CONTEXT' => $this->dehydrateContext(),
                    'HYPERVEL_INVOKABLE_CLOSURE' => base64_encode(
                        serialize(new SerializableClosure($task))
                    ),
                ])->command($command);

                if ($timeout !== null) {
                    $process->timeout($timeout);
                }
            }
        })->start()->wait();

        $decoded = [];

        foreach (array_keys($wrapped) as $key) {
            $result = $results[$key];

            // @phpstan-ignore method.nonObject (the pool returns a result for every process it started)
            if ($result->failed()) {
                // @phpstan-ignore method.nonObject (the pool returns a result for every process it started), method.nonObject (the pool returns a result for every process it started)
                throw new Exception('Concurrent process failed with exit code [' . $result->exitCode() . ']. Message: ' . $result->errorOutput());
            }

            // @phpstan-ignore method.nonObject (the pool returns a result for every process it started)
            $decoded[$key] = SerializedClosureResult::decode($this->parseEnvelope($result->output(), $envelopeKeys[$key]));
        }

        return $decoded;
    }

    /**
     * Extract the signed result envelope from the given process output.
     *
     * @return ResultEnvelope
     *
     * @throws RuntimeException
     */
    protected function parseEnvelope(string $output, #[SensitiveParameter] string $key): array
    {
        return SerializedClosureResult::parseEnvelope($output, $key);
    }

    /**
     * Get the dehydrated context to pass to the child process.
     *
     * Overrides may return false to omit the context from the child's environment.
     */
    protected function dehydrateContext(): string|false
    {
        return base64_encode(serialize(Container::getInstance()->make(ContextRepository::class)->dehydrate()));
    }

    /**
     * Start the given tasks in the background after the current task has finished.
     */
    public function defer(Closure|array $tasks): DeferredCallback
    {
        $command = Application::formatCommandString('invoke-serialized-closure');

        return defer(function () use ($tasks, $command) {
            foreach (Arr::wrap($tasks) as $task) {
                $this->processFactory->path(base_path())->env([
                    '__HYPERVEL_CONTEXT' => $this->dehydrateContext(),
                    'HYPERVEL_INVOKABLE_CLOSURE' => base64_encode(
                        serialize(new SerializableClosure($task))
                    ),
                ])->run($command . ' 2>&1 &');
            }
        });
    }
}
