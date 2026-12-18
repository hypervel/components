# Blade rendering benchmarks

Run from the components root on an idle machine. Compare independently installed worktrees with the same PHP settings, alternating which runs first for at least five fresh processes per side. See [measurements](results.md).

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/View/benchmark.php
```

The component cases create a component per operation. `data-*` prepares template variables, `render-*` renders the component through Blade, and `cold-data-*` clears the component caches before preparing variables. The suffix counts public helper methods. `custom` uses five helpers and overrides the method variable factory.

The view cases render a single template (`single`), a loop that reads each row and its iteration number (`loop-500`), 50 partials (`includes-50`), or 50 component tags (`components-50`). In `once-500`, each row includes a partial with a distinct `@once` ID.

The mail cases create a receipt with two initialized public properties and one unset property. `mail-data` prepares view data, `cold-mail-data` clears the mailable metadata before each read, and `mail-render` renders the full message through Blade without sending it.

The harness checks the HTML and warms the compiled views before timing. With CLI OPcache enabled it also checks that PHP cached the compiled files. Use `--scenarios=data-5,render-5` for a subset and `--json` for machine-readable results. The [HTTP benchmark](../Http/README.md) measures ten component tags in a request.
