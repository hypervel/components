# Container benchmarks

This developer-only harness times `call()` with several forms of callable and `make()` and `get()` for shared, scoped and bound services and classes built with parameters. It shows what a change to the resolution path costs or saves for each kind. It is not an application command or part of the PHPUnit suite.

See [recorded measurements](results.md).

Run from the components root on an idle machine:

```shell
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Container/benchmark.php
php -d opcache.enable_cli=1 -d opcache.jit=disable tests/Benchmarks/Container/benchmark.php --scenarios=make-singleton,make-scoped --json
```

Each scenario is a tight loop over one call on a prepared container. The scenarios that need a contextual binding, a callback, an extender or a container class of their own use containers of their own, so the others are measured without them. `--scenarios` accepts comma-separated names. `--samples` sets the number of timed samples (default 7) and `--sample-ms` their length (default 200); `--operations` fixes the loop count instead. The table shows nanoseconds per call (median, minimum and maximum of the samples) and the peak heap one call adds. `--json` prints the same figures as JSON.

## Coverage

| Scenarios | Purpose |
|---|---|
| `call-closure-empty`, `call-closure`, `call-closure-new` | A closure without parameters, a reused closure with one dependency and a closure with one dependency created on every call |
| `call-array`, `call-array-three` | Array callables with zero or three dependencies |
| `call-string`, `call-first-class` | The same three-dependency method as a `Class@method` string and a first-class callable |
| `call-bound`, `call-bound-string` | A method binding invoked through an array or a `Class@method` string |
| `make-singleton`, `get-singleton` | A resolved `singleton()` binding, looked up by its own name |
| `make-alias` | The same service looked up by an alias |
| `make-auto-singleton` | A resolved class with no binding |
| `make-scoped` | A `scoped()` binding, which is read from coroutine context on every call |
| `make-bound` | A `bind()` binding, which is built on every call |
| `make-bound-class` | A contract bound to a concrete class that is also resolved directly as an auto-singleton |
| `make-bound-three`, `make-bound-three-miss`, `make-bound-three-hit` | A bound class with three service dependencies. The first service has no contextual binding, a binding for another consumer or a binding for this consumer |
| `make-bound-three-alias-miss`, `make-bound-three-alias-hit` | The same miss and hit with three aliases for the first service. The contextual binding was registered under the last alias before the aliases were added |
| `make-bound-default`, `make-bound-default-miss`, `make-bound-default-hit` | A bound class with an integer default, with the same three contextual binding cases |
| `build-attributes`, `build-attributes-listener` | Build a class with `#[Singleton]` and a `#[Give]` parameter, without and with an after-resolving callback for `Give` |
| `make-singleton-with-contextual`, `make-scoped-with-contextual`, `make-bound-default-unrelated` | A resolved singleton, a scoped service and a class with an integer default in a container with a contextual binding for an unrelated service |
| `make-contextual-target`, `make-before-resolving` | Resolved singletons that still go through the whole lookup on every call: one that a contextual binding replaces for some class, and one in a container with a before-resolving callback |
| `make-bound-alias` | The `bind()` binding looked up by an alias, as a controller's `Request` parameter asks for the request |
| `make-bound-after-resolving` | A `bind()` binding in a container that holds after-resolving callbacks for seven other types, as a booted application does: two loaded classes, three that are not loaded and two names that are no class |
| `make-bound-resolving-match` | The same with one more callback, which applies to the service and runs |
| `make-bound-extended`, `make-bound-custom-container` | `bind()` bindings that take every step on every call: one with an extender, and one in a container class that overrides a step of the resolution |
| `make-transient` | `makeTransient()` of a class with no binding, which is built on every call and never remembered |
| `make-with-parameters`, `make-with-dependency` | A class with no binding built with parameters, as the query builder makes a paginator: every constructor argument given, and one given with one resolved from the container |
| `make-with-parameters-bound` | The same for a class the application has bound its own class for |
| `build-with-parameters` | `buildWith()`, which Blade components and data objects are built through |

## Comparing revisions

Run the same script in independently installed baseline and modified worktrees with the same PHP build and settings. Start a new process for each run, alternate which worktree goes first, and compare the medians of at least five runs each. Read the scoped, contextual, before-resolving, extended and custom-container scenarios as well as the ones a change serves: they show what a shortcut costs the lookups that cannot use it.
