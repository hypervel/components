# Blade component benchmarks

Run from the components root on an idle machine. Compare independently installed worktrees with the same PHP settings, alternating which runs first for at least five fresh processes per side. See [measurements](results.md).

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/View/benchmark.php
```

Each operation creates a component. `data-*` prepares template variables, `render-*` renders the component through Blade, and `cold-data-*` clears the component caches before preparing variables. The suffix counts public helper methods. `custom` uses five helpers and overrides the method variable factory.

The harness checks the HTML and warms the compiled views before timing. With CLI OPcache enabled it also checks that PHP cached the compiled files. Use `--scenarios=data-5,render-5` for a subset and `--json` for machine-readable results. The [HTTP benchmark](../Http/README.md) measures ten component tags in a request.
