# Route dispatch benchmarks

Run from the components root on an idle machine.

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Routing/benchmark.php
```

Compare a controller method (`controller-*`) with the same method as a first-class callable (`closure-*`). The route is already bound. The scenarios cover no parameters, an integer ID, the current request, a service with an ID and a default, a contextual attribute and a bound object. Each action must return the expected value before timing.

`controller-cold` clears the dispatcher's parameter cache before each mixed action. The container stays warm. `bind-and-dispatch` starts with a compiled match, replaces the ID with an object and dispatches the controller. It excludes database work.

Select cases with `--scenarios=controller-show,closure-show`. Use `--json` for nanoseconds per call and additional peak heap in bytes. Run identical scripts in independently installed worktrees, alternating the order of fresh processes for at least five pairs. Compare medians and ranges. See [results](results.md).
