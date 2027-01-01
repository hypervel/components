# Pagination and translation benchmarks

Run from the components root on an idle machine.

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Pagination/benchmark.php
```

Numbered pages have no items so the timing covers links and translated labels. The small page has four links between the previous and next controls. The middle and filtered pages have a sliding window. Each range contains ten URLs.

The cursor page holds one model and has both a previous and a next page. The subclass cases measure the cost of keeping overridable methods in use.

The `cursor-build-` cases build a page of 15 from 16 models, as a query does, with a date and the id as cursor keys. `cursor-build-15` stops there, `cursor-build-read-15` reads the next and previous cursors and `cursor-build-through-15` converts the items first.

Translation cases use `__()` with an in-memory loader. English is the current and fallback locale. The fallback case requests French. The nested and literal cases distinguish walking an array from finding a key containing a dot.

The `files-` cases use a file loader with two language paths and no JSON file, and run each operation in a new coroutine because missing files are only remembered for one execution. `files-coroutine` is the empty coroutine, `files-first` looks up one translated key and `files-untranslated` looks up 20 strings that have no translation.

Use `--scenarios=page-small,translate-label --json` to select cases and print timings and peak heap as JSON. Compare at least five fresh process pairs in independent worktrees with identical dependencies and PHP settings. Alternate which worktree runs first.

See [recorded measurements](results.md).
