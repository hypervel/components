# Logging benchmarks

Run from the components root on an idle machine. Use the same script and independently installed dependencies in both worktrees. Alternate which tree goes first, starting a fresh process each time. Compare medians and ranges over at least seven runs per tree.

```shell
taskset -c 2 php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable tests/Benchmarks/Log/benchmark.php --samples=3 --sample-ms=40 --json
```

The benchmark writes to a temporary file through a stack with one single-file channel. It checks that an HTTP request returns the expected JSON and logs the message with its placeholder filled in. Each timed request runs in a fresh coroutine through `Server::onRequest()`. No traffic crosses a socket.

Use `--scenarios=handler,write,facade` to compare the stream handler (including formatting), the resolved logger and the facade. The other cases cover cached channel lookup, a filtered debug message, the wrapper around a null logger, UID lookup and formatting alone. Each operation in `concurrent-320` runs 16 coroutines writing 20 messages each to the same file.

The report gives nanoseconds per operation and peak heap added in bytes. File timings depend on the filesystem and coroutine hooks. See [recorded measurements](results.md).
