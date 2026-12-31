<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Exceptions\Renderer;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Engine\Coroutine;

use function count;
use function mb_strcut;
use function strlen;

class Listener
{
    /**
     * The Context key for storing executed queries.
     */
    protected const string QUERIES_CONTEXT_KEY = '__foundation.exception_renderer.queries';

    /**
     * The maximum number of queries to store.
     */
    protected const int MAX_QUERIES = 100;

    /**
     * Register the appropriate listeners on the given event dispatcher.
     */
    public function registerListeners(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->onQueryExecuted(...));
    }

    /**
     * Return the queries that have been executed.
     *
     * @return array<int, array{connectionName: ?string, time: ?float, sql: string}>
     */
    public function queries(): array
    {
        return CoroutineContext::get(self::QUERIES_CONTEXT_KEY, []);
    }

    /**
     * Listen for the query executed event.
     */
    public function onQueryExecuted(QueryExecuted $event): void
    {
        if ($event->pretending) {
            return;
        }

        // Append in place without copying the growing log. Subclasses may override queries().
        $context = static::class === self::class ? Coroutine::getContextFor() : null;
        $queries = $context === null ? $this->queries() : [];

        if (count($context[self::QUERIES_CONTEXT_KEY] ?? $queries) >= self::MAX_QUERIES) {
            return;
        }

        $sql = strlen($event->sql) <= 2000
            ? $event->sql
            : mb_strcut($event->sql, 0, 2000);
        $query = [
            'connectionName' => $event->connectionName,
            'time' => $event->time,
            'sql' => $sql,
        ];

        if ($context !== null) {
            $context[self::QUERIES_CONTEXT_KEY][] = $query;
        } else {
            $queries[] = $query;
            CoroutineContext::set(self::QUERIES_CONTEXT_KEY, $queries);
        }
    }
}
