<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;

/** @internal */
final class ConnectionScope
{
    private static int $nextId = 0;

    private readonly int $id;

    private readonly string $prefix;

    public function __construct()
    {
        // Context entries can outlive an application and PHP can reuse object IDs.
        $this->id = ++self::$nextId;
        $this->prefix = '__database.connection.' . $this->id . '.';
    }

    public function connectionKey(string $name): string
    {
        return $this->prefix . $name;
    }

    public function override(): ?string
    {
        /** @var array<int, string> $defaults */
        $defaults = CoroutineContext::get(Coroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY, []);

        return $defaults[$this->id] ?? null;
    }

    public function setOverride(?string $name): void
    {
        // Child coroutines inherit the names by value, independently of held connections.
        /** @var array<int, string> $defaults */
        $defaults = CoroutineContext::get(Coroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY, []);
        if ($name === null) {
            unset($defaults[$this->id]);
        } else {
            $defaults[$this->id] = $name;
        }

        if ($defaults === []) {
            CoroutineContext::forget(Coroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY);
        } else {
            CoroutineContext::set(Coroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY, $defaults);
        }
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function using(?string $name, callable $callback): mixed
    {
        $previous = $this->override();
        $this->setOverride($name);

        try {
            return $callback();
        } finally {
            $this->setOverride($previous);
        }
    }
}
