<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Support\Env;
use Meilisearch\Client as MeilisearchClient;
use RuntimeException;

use function in_array;
use function is_string;
use function str_starts_with;

/**
 * Add Meilisearch support to an integration test.
 *
 * Use this trait on a test case and set MEILISEARCH_HOST. MEILISEARCH_PORT
 * and MEILISEARCH_KEY may also be configured. Test indexes are isolated and
 * cleaned up using a TEST_TOKEN-based prefix.
 */
trait InteractsWithMeilisearch
{
    /**
     * The test prefix for index isolation.
     */
    protected string $meilisearchTestPrefix = '';

    /**
     * The Meilisearch client instance.
     */
    protected ?MeilisearchClient $meilisearch = null;

    /**
     * Set up Meilisearch for testing (auto-called by setUpTraits).
     *
     * Meilisearch integration tests are opt-in via MEILISEARCH_HOST. Port and
     * key settings are only read after MEILISEARCH_HOST is present.
     */
    protected function setUpInteractsWithMeilisearch(): void
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        if (Env::get('MEILISEARCH_HOST') === null) {
            $this->markTestSkipped(
                'Set MEILISEARCH_HOST to run Meilisearch integration tests for ' . static::class
            );
        }

        if ($this->meilisearchTestPrefix === '') {
            $this->computeMeilisearchTestPrefix();
        }

        $this->initializeMeilisearchClient();
        $this->meilisearch->health();
        // getIndexes() requires auth - use it to verify credentials
        $this->meilisearch->getIndexes();
        $this->cleanupMeilisearchIndexes();
    }

    /**
     * Tear down Meilisearch (auto-called via beforeApplicationDestroyed).
     */
    protected function tearDownInteractsWithMeilisearch(): void
    {
        if ($this->meilisearch === null) {
            return;
        }

        try {
            $this->cleanupMeilisearchIndexes();
        } finally {
            $this->meilisearch = null;
        }
    }

    /**
     * Initialize the Meilisearch client.
     *
     * @phpstan-assert !null $this->meilisearch
     */
    protected function initializeMeilisearchClient(): void
    {
        $this->meilisearch = new MeilisearchClient(
            $this->getMeilisearchHost(),
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment), argument.type (the variable holds the API key)
            Env::get('MEILISEARCH_KEY', '')
        );
    }

    /**
     * Compute the test prefix for parallel-safe index names.
     */
    protected function computeMeilisearchTestPrefix(): void
    {
        $base = 'test_';
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parallel test runner sets each process's token in its environment)
        $token = Env::get('TEST_TOKEN', '');

        $this->meilisearchTestPrefix = $token !== '' ? "{$base}{$token}_" : $base;
    }

    /**
     * Get the Meilisearch host URL.
     *
     * Builds URL from MEILISEARCH_HOST and MEILISEARCH_PORT env vars.
     */
    protected function getMeilisearchHost(): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $host = Env::get('MEILISEARCH_HOST', '127.0.0.1');
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (integration tests read service settings from the test process environment)
        $port = Env::get('MEILISEARCH_PORT', '7700');

        return "http://{$host}:{$port}";
    }

    /**
     * Clean up all test indexes matching the test prefix.
     */
    protected function cleanupMeilisearchIndexes(): void
    {
        if ($this->meilisearch === null) {
            return;
        }

        $taskUids = [];
        $indexes = $this->meilisearch->getIndexes();

        foreach ($indexes->getResults() as $index) {
            // @phpstan-ignore argument.type (an index returned by the server has a UID)
            if (str_starts_with($index->getUid(), $this->meilisearchTestPrefix)) {
                // @phpstan-ignore argument.type (an index returned by the server has a UID)
                $task = $this->meilisearch->deleteIndex($index->getUid());

                /** @var int $taskUid */
                $taskUid = $task['taskUid'];
                $taskUids[] = $taskUid;
            }
        }

        foreach ($taskUids as $taskUid) {
            $this->waitForMeilisearchTask($taskUid);
        }
    }

    /**
     * Wait for all pending Meilisearch tasks to complete.
     */
    protected function waitForMeilisearchTasks(int $timeoutMs = 5000): void
    {
        if ($this->meilisearch === null) {
            return;
        }

        $tasks = $this->meilisearch->getTasks();

        foreach ($tasks->getResults() as $task) {
            if (! is_string($task['indexUid'] ?? null)
                || ! str_starts_with($task['indexUid'], $this->meilisearchTestPrefix)) {
                continue;
            }

            if (in_array($task['status'], ['enqueued', 'processing'], true)) {
                /** @var int $taskUid */
                $taskUid = $task['uid'];
                $this->waitForMeilisearchTask($taskUid, $timeoutMs);
            }
        }
    }

    /**
     * Wait for a Meilisearch task to complete successfully.
     */
    protected function waitForMeilisearchTask(int $taskUid, int $timeoutMs = 5000): void
    {
        // @phpstan-ignore method.nonObject (tasks are awaited while the client is set)
        $task = $this->meilisearch->waitForTask($taskUid, $timeoutMs);

        if ($task['status'] !== 'succeeded') {
            throw new RuntimeException(
                $task['error']['message']
                    ?? "Meilisearch task [{$task['uid']}] ended with status [{$task['status']}]."
            );
        }
    }
}
