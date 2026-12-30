<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Foundation\Testing\SearchTestPrefix;
use Hypervel\Support\Env;
use Meilisearch\Client as MeilisearchClient;
use Meilisearch\Contracts\IndexesQuery;
use Meilisearch\Contracts\TasksQuery;
use RuntimeException;

use function count;
use function is_string;
use function str_starts_with;

/**
 * Add Meilisearch support to an integration test.
 *
 * Use this trait on a test case and set MEILISEARCH_HOST. MEILISEARCH_PORT
 * and MEILISEARCH_KEY may also be configured.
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

        $explicitPrefix = $this->meilisearchTestPrefix !== '';
        if (! $explicitPrefix) {
            $this->computeMeilisearchTestPrefix();
        }

        $this->initializeMeilisearchClient();
        if ($explicitPrefix) {
            $this->cleanupMeilisearchIndexes();
        } else {
            $this->meilisearch->getIndexes((new IndexesQuery)->setLimit(1));
        }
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
        $this->meilisearchTestPrefix = SearchTestPrefix::generate();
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
        foreach ($this->meilisearchIndexNames() as $name) {
            $task = $this->meilisearch->deleteIndex($name);
            /** @var int $taskUid */
            $taskUid = $task['taskUid'];
            $taskUids[] = $taskUid;
        }

        foreach ($taskUids as $taskUid) {
            $this->waitForMeilisearchTask($taskUid);
        }
    }

    /** @return list<string> */
    protected function meilisearchIndexNames(): array
    {
        // Deleting between pages would shift the remaining offsets.
        $names = [];
        $offset = 0;
        do {
            $page = $this->meilisearch->getIndexes((new IndexesQuery)->setOffset($offset)->setLimit(1000));
            foreach ($page->getResults() as $index) {
                $name = $index->getUid();
                if ($name !== null && str_starts_with($name, $this->meilisearchTestPrefix)) {
                    $names[] = $name;
                }
            }
            $offset += count($page->getResults());
        } while ($offset < $page->getTotal());

        return $names;
    }

    protected function waitForMeilisearchTasks(int $timeoutMs = 5000): void
    {
        if ($this->meilisearch === null) {
            return;
        }

        // The SDK maps both a missing cursor and task zero to 0. Start at the oldest.
        $query = (new TasksQuery)->setStatuses(['enqueued', 'processing'])->setReverse(true);
        do {
            $page = $this->meilisearch->getTasks($query);
            foreach ($page->getResults() as $task) {
                if (is_string($task['indexUid'] ?? null)
                    && str_starts_with($task['indexUid'], $this->meilisearchTestPrefix)) {
                    /** @var int $taskUid */
                    $taskUid = $task['uid'];
                    $this->waitForMeilisearchTask($taskUid, $timeoutMs);
                }
            }
            $query->setFrom($page->getNext());
        } while ($page->getNext() !== 0);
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
