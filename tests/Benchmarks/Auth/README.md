# Authorization benchmarks

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Auth/benchmark.php
```

Each operation calls `Gate::allows()`. The class and closure cases check registered callbacks. The policy cases pass a document to a registered policy. The listener case dispatches `GateEvaluated` to one listener. The other gates have a dispatcher with no listeners. The `for-user` case creates the user-specific gate on every call.

Use `--scenarios=policy,policy-dashed,rotating` to compare one plain ability, one repeated dashed ability and a cycle of 2,048 distinct dashed names that the policy does not implement. The cycle exceeds the conversion cache capacity.
