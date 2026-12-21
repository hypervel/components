# Event dispatch benchmarks

Measure the dispatcher with a listener instance already registered in the container. The handlers do no work. See [recorded measurements](results.md).

Run from the components root on an idle machine.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Events/benchmark.php
```

Use `--scenarios=class-method,observer` to select cases. The shared runner accepts `--samples`, `--sample-ms`, `--operations` and `--json`.

| Scenarios | Work per operation |
| --- | --- |
| `broadcast` | Build a broadcast job and prepare its public fields without sending it |
| `unhandled` | Dispatch an event with no receivers |
| `first-dispatch` | Create a dispatcher, register a class method, dispatch once and forget the listener |
| `class`, `class-method`, `class-array`, `closure` | Dispatch to one exact listener using each registration form |
| `wildcard` | Send the event name and payload to a matching class listener |
| `observer`, `observe-all` | Notify an exact class observer or a catch-all closure |
| `observe-overlap` | Notify both a catch-all observer and a matching prefix observer |
| `prefix-miss-1`, `prefix-hit-1`, `prefix-miss-12`, `prefix-hit-12` | Dispatch with one or twelve trailing-star patterns and zero or one matching listener |
| `has-prefix-1`, `has-prefix-12` | Check for a listener when none of the prefixes match |
| `overlap` | Dispatch to both a prefix and a suffix listener |

The [Eloquent suite](../Eloquent/README.md) measures a model save with one class observer.
