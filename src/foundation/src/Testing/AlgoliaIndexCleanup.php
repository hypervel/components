<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Algolia\AlgoliaSearch\Model\Search\FetchedIndex;
use Algolia\AlgoliaSearch\Model\Search\GetTaskResponse;
use Closure;
use RuntimeException;

use function is_string;

/** @internal */
class AlgoliaIndexCleanup
{
    /** @param Closure(string): bool $owns */
    public static function delete(SearchClient $client, Closure $owns): void
    {
        $primaries = [];
        $replicas = [];
        /** @var list<array{name: string, primary?: string}|FetchedIndex> $indexes */
        $indexes = $client->listIndices()['items'] ?? [];
        foreach ($indexes as $index) {
            $name = $index['name'] ?? null;
            if (! is_string($name) || ! $owns($name)) {
                continue;
            }

            $primary = $index['primary'] ?? null;
            if (is_string($primary) && $primary !== '') {
                $replicas[] = $name;
            } else {
                $primaries[] = $name;
            }
        }

        // Algolia only allows a replica to be deleted after its primary releases it.
        self::deleteIndexes($client, $primaries);
        self::deleteIndexes($client, $replicas);
    }

    /** @param list<string> $names */
    private static function deleteIndexes(SearchClient $client, array $names): void
    {
        $tasks = [];
        foreach ($names as $name) {
            /** @var array{taskID: int} $task */
            $task = $client->deleteIndex($name);
            $tasks[] = ['indexName' => $name, 'taskID' => $task['taskID']];
        }

        $failure = null;

        foreach ($tasks as $task) {
            /** @var null|array<string, mixed>|GetTaskResponse $result */
            $result = $client->waitForTask($task['indexName'], $task['taskID']);

            if (($result['status'] ?? null) !== 'published') {
                $failure ??= new RuntimeException(
                    "Algolia index deletion task [{$task['taskID']}] for [{$task['indexName']}] did not complete."
                );
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }
}
