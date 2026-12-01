Activity Log for Hypervel
===

Documentation: https://hypervel.org/docs/activity-log

## Differences From Spatie Laravel Activity Log

- Public names use `ActivityLog` and `activity-log` casing. The global
  `activity()` helper is retained.
- `activity(null)` selects the configured default. Empty string and `"0"` are
  distinct log names. `useLog(null)` and `inLog(null)` explicitly set a null name.
- Automatic model logging uses the event's in-memory snapshot without another
  subject query. `refreshBeforeLogging()` provides an explicit,
  transaction-only refresh for database-generated values.
- Dotted relation attributes retain the configured key even when traversal
  resolves a snake-case, camel-case, or dynamic-relation alias.
- Optional buffering is coroutine-scoped, transaction-aware, and flushed in
  bounded batches at Hypervel lifecycle boundaries.
- `setLogStatus()` is replaced by `enableLogging()`, `disableLogging()`, and
  `withoutLogging()`. Tests reset callbacks through `flushState()` rather than
  the upstream test-only `clearBeforeLoggingCallbacks()` alias.
- This package cannot be installed alongside `spatie/laravel-activitylog`
  because both packages provide `activity()` and use the same default table.

Ported from: https://github.com/spatie/laravel-activitylog
