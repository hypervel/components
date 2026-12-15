# Queue benchmarks

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Queue/benchmark.php
```

The `backoff-*` cases format the retry delay for an object job. The `payload-*` cases build the complete JSON payload for the same job without sending it to a queue. Each set covers an absent delay, a single delay in seconds, a deadline, a schedule of seconds, a schedule with a deadline and a collection. Use `--scenarios=backoff-schedule,payload-schedule` to run just the integer schedule.
