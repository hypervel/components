# Differences from upstream

- `Integration::missingAttributeViolationReporter()` is unavailable. Reading a missing attribute on a retrieved model throws, so report `MissingAttributeException` through the exception handler.
- Events are sent asynchronously through a bounded, reusable transport pool. Telemetry is dropped when every transport is busy, and worker-exit delivery is best effort.
- HTTP transactions have no `app.bootstrap` or `app.php.autoload` spans, and the `SENTRY_AUTOLOAD` constant has no effect. Workers boot once before serving requests, so no request includes application bootstrap.
- `HttpClientIntegration` instruments every Guzzle client through global middleware instead of HTTP client events. Its spans use the `auto.http.guzzle` origin rather than `auto.http.client`. Trace headers still propagate when HTTP spans and breadcrumbs are disabled. See [performance monitoring](https://hypervel.org/docs/sentry#performance-monitoring).
- `ConsoleSchedulingIntegration` has no `useCacheStore()` method. Background scheduled tasks run in a coroutine of the scheduler process, so their check-ins never pass through the cache to another process.
- Upstream's CLI coding-agent setup hint (`AgentHintIntegration` and `SETUP_CHECKLIST.md`) is not ported, so `SENTRY_AGENT_HINTS` and `agent_setup_complete` are unnecessary. Use `sentry:publish`, `sentry:test`, and the [installation guide](https://hypervel.org/docs/sentry#installation) instead.
