# Pipeline benchmarks

Compare a reusable `toClosure()` pipeline (`run-*`) with `send()->then()` on the same configured pipeline (`once-*`). The latter builds the closures every time. The container is warm and resolves class pipes on each invocation.

Run from the components root on an idle machine.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Pipeline/benchmark.php
```

The empty and single cases isolate fixed costs. The others use five pipes. Compare class names with route descriptors, both plain (`classes`, `descriptors`) and with an argument (`arguments`, `parameters`). The remaining cases cover supplied objects, invokable objects, closures and a mix that includes an array callable. Each case checks the result before timing.

Use `--scenarios=run-classes,once-classes` to select cases and `--json` for timings in nanoseconds and peak heap in bytes. Run identical scripts in independently installed worktrees. Alternate the order of fresh processes for at least five pairs and compare medians and ranges. See [recorded measurements](results.md).
