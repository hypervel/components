# String benchmarks

Run from the components root on an idle machine. See [recorded measurements](results.md).

```shell
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Strings/benchmark.php
```

The `contains`, `starts`, `ends` and `match` cases search the same file path with one value (`-single`) or a list whose second value matches (`-list`). Use `--scenarios=contains-ignore-case,parse-callback` to measure Unicode case folding and parsing a class listener.

The `studly` and `camel` cases convert a single word, an ASCII column name and a hyphenated Unicode name. `studly-normalize` also lowercases acronyms before joining the words.
