# Container benchmarks

This developer-only harness times looking a service up in the container: `make()` and `get()` for services that are already resolved, and for scoped and bound services, which are resolved on every call. It shows what a change to the resolution path costs or saves for each kind. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Container/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Container/benchmark.php --scenarios=make-singleton,make-scoped --json
```

Each scenario is a tight loop over one call on a prepared container. The scenarios that need a contextual binding or a before-resolving callback use containers of their own, so the others are measured without them. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per call (median, minimum and maximum of the samples) and the peak heap one call adds. `--json` prints the same figures as JSON.

## Coverage

| Scenarios | Purpose |
|---|---|
| `make-singleton`, `get-singleton` | A resolved `singleton()` binding, looked up by its own name |
| `make-alias` | The same service looked up by an alias |
| `make-auto-singleton` | A resolved class with no binding |
| `make-scoped` | A `scoped()` binding, which is read from coroutine context on every call |
| `make-bound` | A `bind()` binding, which is built on every call |
| `make-singleton-with-contextual` | A resolved singleton in a container that has a contextual binding for another service, as an application with such bindings looks every service up |
| `make-contextual-target`, `make-before-resolving` | Resolved singletons that still go through the whole lookup on every call: one that a contextual binding replaces for some class, and one in a container with a before-resolving callback |

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. Read the scoped, bound, contextual and before-resolving scenarios as well as the shared ones: they show what a shortcut for resolved services costs the lookups that cannot use it.
