# Inertia response benchmarks

Run from the components root on an idle machine.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Inertia/benchmark.php
```

Use `--scenarios=visit,reload` to select cases. The [HTTP benchmark](../Http/README.md) describes the shared timing options and comparison procedure. See [recorded results](results.md).

`visit` and `reload` send Inertia requests through `Server::onRequest()`, each in a fresh coroutine. The dashboard reads the user from an array-backed session using an encrypted cookie. A normal visit returns 50 notifications, filters and preferences. The partial reload requests only the deferred count. Both responses are checked before timing. Running this separately keeps the adapter's global middleware out of the other HTTP benchmarks.

The remaining cases include construction of a fresh resolver and exclude HTTP handling and JSON encoding.

| Scenario | Work |
| --- | --- |
| `props` | Resolve the dashboard with shared, lazy, deferred, optional and once props |
| `only` | Select the whole notifications array |
| `except` | Exclude the first notification's owner |
| `late-closure` | Resolve a callback in the last row of an otherwise plain array |
| `broadcast` | Prepare the same 50 rows for a broadcast without page filtering |
