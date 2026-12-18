# Route dispatch benchmarks

Run from the components root on an idle machine.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Routing/benchmark.php
```

Compare a controller method (`controller-*`) with the same method as a first-class callable (`closure-*`). The route is already bound. The scenarios cover no parameters, an integer ID, the current request, a service with an ID and a default, a contextual attribute and a bound object. Each action must return the expected value before timing.

`controller-cold` clears the dispatcher's parameter cache before each mixed action. The container stays warm. `bind-and-dispatch` starts with a compiled match, replaces the ID with an object and dispatches the controller. It excludes database work.

Select cases with `--scenarios=controller-show,closure-show`. Use `--json` for nanoseconds per call and additional peak heap in bytes. Run identical scripts in independently installed worktrees, alternating the order of fresh processes for at least five pairs. Compare medians and ranges. See [results](results.md).

## Matching

Run `matching.php` with the same PHP settings to compare the live collection with the server's compiled matcher. Both tables contain 500 GET routes with a numeric ID. The `plain` table has no host constraints. In `domains`, 50 routes belong to another host and take precedence over the general routes.

The first, middle and last cases bind the same ID at different positions. The miss includes handling a 404. The index case reads the public GET list separately from matching.

The smaller `mixed` and `ports` tables combine a static index with GET, POST and PROPFIND routes that take an ID. The `ports` table assigns GET and POST to different listeners. PROPFIND uses the shared table for other ports. Both sets check the matched name and parameters before timing. The `construct` cases measure building the collection from compiled data, excluding route registration and regex compilation.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Routing/matching.php --scenarios=domains-live-first,domains-compiled-first
```

## Parameter binding

Run `bindings.php` with the same PHP settings to time parameter binding after a compiled match. Each iteration starts with the original values and runs explicit and implicit binding. The `entry` and `scoped` cases use a `UrlRoutable` object to isolate the cost of binding without a database. The `cold` case clears the implicit binding cache before each call. For a real Eloquent lookup, compare `request-direct` and `request-bound` in the [HTTP benchmark](../Http/README.md).

## URL generation

Run `urls.php` with the same PHP settings to measure a warm URL generator. Each scenario checks the URL before timing. Compare plain paths and assets with named routes that use positional values, model keys, defaults, optional parameters, a custom domain or query strings.
