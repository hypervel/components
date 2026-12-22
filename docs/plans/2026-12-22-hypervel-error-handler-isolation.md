# Keep PHP errors with the Hypervel operation that raised them

Implement and review the Hypervel fixes in `hypervel/components` first. Explore the PHP dependency
changes separately after the framework PR. The Swoole fix is separate work. The goal is to keep
hooked I/O concurrent while preventing a request, job or task from changing how another one handles
warnings, notices and deprecations in the same worker.

PHP shares the active error handler and its stack. Swoole can suspend an ordinary file, DNS, socket
or process call while a library has a temporary handler installed. That handler can swallow a sibling's
warning or throw an unrelated exception, even for an `@` call. If A installs, B installs, then A
restores first, A pops B's handler. A `finally` block alone cannot fix that ordering.

PHP also clears the active handler while invoking it. If Hypervel logs a deprecation and suspends,
B can miss warning conversion entirely. If B installs a handler then, A returns, and B restores
afterwards, B can leave the worker with no handler. See `Zend/zend.c` and
[Swoole #6549](https://github.com/swoole/swoole-src/pull/6549), which was declined.
Hypervel cannot intercept arbitrary replacements of its handler. Do not depend on a runtime flag,
reset the stack between requests, disable hooks, or serialize unrelated work.

## Establish the failure and the contract

- In `tests/Foundation/Bootstrap/HandleExceptionsTest.php`, use the real installed handler
  in a bootstrapped app. Pause a `MessageLogged` listener with a channel, including on the default
  null channel. Prove both handler absence and the precise persistent-loss ordering above. Include
  the control where B restores before A returns. Isolate intentional stack corruption in a child
  process so cleanup cannot disturb PHPUnit.
- For each affected operation, make A wait at the actual boundary and let B emit a known warning.
  Check what **both** callers receive, then trigger a fresh warning after completion and check handler
  identity. In stack tests, install a sentinel below the tested handler and verify that one pop
  exposes it. A duplicate handler can pass an identity check. Cover deprecations, suppression,
  cancellation, exceptional exits and overlapping restores where they change behavior.
  Use gates, local streams, loopback peers or a controlled subprocess
  with timeouts and guaranteed cleanup. Avoid timing guesses and live DNS. Keep plain PHP controls
  for upstream behavior and protect genuine failures as well as successful I/O.
- Check each change against Laravel and the relevant package source, supported minimums, tests
  and upstream history. Preserve public behavior, signatures, named arguments and supported
  overrides. Get owner approval before any departure. Keep new code in the existing package
  structure and follow its Laravel conventions. Extend current tests for distinct failures.
- Prefer fixed releases. For dependency workarounds, use a short `@TODO` with the upstream reference
  and removal condition and test applicable versions. Prepare separate handoffs for
  confirmed unresolved dependency defects. Do not
  submit issues or PRs, patch vendors or add new third-party code without owner authorization.

## Foundation and tests

### Keep the handler available during deprecation reporting

1. Keep reporting inline in `Bootstrap/HandleExceptions` to preserve the original context,
   event order and cancellation behavior. Keep `handleDeprecationError()`, its Testbench
   override and direct calls unchanged. Reuse coverage for suppression, tracing, ignore rules
   and `DeprecatedException`.
2. Have the installed error closure remember the handler it replaced. Compare it by identity
   without requiring it to be callable from Hypervel's scope (it can be private). Keep forwarding to
   the current owner, including when a released handler becomes active again. Only for a
   deprecation in a coroutine with PHP's active handler cleared, restore once and compare
   the exposed handler with the remembered one. If they match, reinstall the same closure
   (`Closure::getCurrent()`). Otherwise install a fresh instance of the same error closure
   remembering the exposed handler. This keeps the stack depth unchanged. Simply pushing
   another entry can grow the stack every time a library's handler outlasts the report.
   - In `finally`, only if the fresh closure is still current, restore once and call
     `set_error_handler(null)` so PHP reinstates the hidden forwarder on return. Leave the
     original or any newer handler alone. Explain briefly why a forwarded report needs
     its own closure. Two overlapping reports must not remove each other's handler.
   - Keep a set of active reporting coroutine IDs on the installing bootstrapper. Check for
     an empty set before looking up the ID. Remove the ID in `finally`. In the installed
     callback return false for the reporting coroutine's own warnings and nested deprecations.
     A forked child must still get normal warning conversion.
3. Register a static shutdown callback capturing only a weak reference to the bootstrapper.
   If still alive, use its existing `forwardsTo('handleShutdown')` checks. A strong reference
   would keep each previous handler and its captures for the process lifetime. Correct the
   `$application` docblock. Keep `release()` unchanged.
4. Cover the file channel, overlapping Guzzle reads, both restore orders, a released handler
   exposed again, nested reporting, a forked child, cancellation and logger failure. Also
   register Monolog's default error handler over Hypervel. Pause one report, start a Guzzle
   read, pause a second report, finish the read and resume the reports in reverse order.
   Verify both reports and that a later warning reaches both Monolog and Hypervel.
5. State the limits for third-party handlers. PHP hides the forwarding callback and its
   error levels during execution. A scope that outlasts a forwarded report can still bypass
   the forwarder for the rest of the worker's lifetime. A temporary handler can miss its
   own warning. A custom error mask can
   widen or narrow even without a yield. For example, a separately registered Monolog handler
   limited to deprecations can start receiving ordinary warnings after one report. Hypervel's
   normal Monolog logging does not install that handler.

### Balance the test helper

`InteractsWithDeprecationHandling` currently pushes the old handler again and treats a null prior
handler as if nothing was installed. Keep Laravel's fluent methods and the meaning of
`$originalDeprecationHandler`. Reuse a closure per test case. Install it only when it is
not already current, including when a new application has installed its own handler.
Restore only when that closure is current. For suppressed non-deprecation errors return
false so PHP records them in `error_get_last()`, as in `HandleExceptions::handleError()`.
Extend the concern tests for null and non-null predecessors, repeated toggles, a newer handler,
restoration of the underlying handler and mask, and a suppressed warning.
This helper changes test-wide behavior and cannot promise isolation between concurrent tests.

### Keep test helpers tied to the right application

On teardown and before creating a replacement application, discard saved exception handlers,
Vite instances and deferred callback collections. Boot callbacks can save the new application's
handler. Failed refresh restores the container and facades for teardown. A plain refresh stacks PHP
handlers, so clear the saved deprecation handler only on teardown or when restoring it.
Check collection after `withoutDeprecationHandling()` and a Testbench reload. Cover a
deprecation toggle in `defineEnvironment()` and clear default headers and server variables
on teardown so a reload starts without the previous request's credentials.

On restore, forget each saved binding. Invalidate cached Vite and Exceptions facade roots when
replacing the underlying service, preserving the active exception fake. Use `instance()` directly
for deferred callbacks. Calling `withDefer()` without a prior swap must leave queued work intact.

## Fix boundaries Hypervel controls

### Validation

- In `ValidatesAttributes::validateEmail()`, pass `Hypervel\Validation\DnsGetRecordWrapper`,
  a subclass of Egulias' `DNSGetRecordWrapper`, to `DNSCheckValidation` for real `email:dns`. Keep
  `FakeDnsGetRecordWrapper` intact. Give the adapter the validator's `getDnsRecords(...)`
  callable so both rules use the same resolver. Suppress warnings at the adapter call so
  standalone validation also handles failures quietly. Map false and non-cancellation lookup
  exceptions to `new DNSRecords([], true)`. Preserve empty responses, record types and fallback rules.
- Rethrow cancellation unchanged before translating either rule's failures. In particular,
  `validateActiveUrl()` catches `Exception` and currently returns false even on cancellation.
  Check `Coroutine::causedByCancellation($exception)` there. Override `getDnsRecords()` in
  the test to wait on a channel, then cancel the caller with exception delivery enabled. Test
  the email adapter at the lookup inside its error handling. Keep false for ordinary URL failures.
- Test the injected path, including a simultaneous unrelated suppressed file miss, true lookup
  failures and valid results. Track [Egulias #378](https://github.com/egulias/EmailValidator/pull/378)
  instead of duplicating it. Verify warning conversion and RPC failures before removing the adapter.

### PSR-7 requests and responses

- `RoutingServiceProvider` lets discovery select Nyholm. Reading an uploaded file via
  `getUploadedFiles()['file']->getStream()->getContents()` can turn B's warning into a read exception.
  Apps with the bridge and Guzzle but neither discovery nor Nyholm cannot construct the bridge
  with even one factory missing.
- Use Guzzle explicitly for these two bindings. This approved departure from Laravel's
  automatic factory choice protects upload reads and supports split installs. Apps that
  rely on discovery for a different implementation can rebind the two interfaces.
  Explain the change in `src/docs/porting-from-laravel.md` and `src/routing/DIFFERENCES.md`.
- Lazily reuse one stateless `PsrHttpFactory` on the provider for both bindings. Pass one
  `GuzzleHttp\Psr7\HttpFactory` for all four arguments. Routing already requires the bridge.
  Create fresh request and response objects per resolution, preserve body merging,
  and leave global discovery alone. Declare `guzzlehttp/psr7 ^3.6.2` directly
  in Routing, matching `hypervel/guzzle`. Align the root and all split packages that require
  PSR-7 on this minimum. Correct `src/docs/requests.md` and verify split installs
  with and without Nyholm/discovery, including the starter app.
- Extend `tests/Integration/Routing/RoutingServiceProviderTest.php` for factory selection,
  nested uploads, read failures and sibling warnings. Reuse Foundation's existing body
  merging and JSON tests. The response binding builds an ordinary empty
  response. Passport's personal-token request has no uploaded files and already requires Nyholm.
  Avoid unrelated factory changes. Guzzle's scoped capture has the mixed-handler limit below.

### Files and uploads

- `RequestBridge` sets the Symfony upload test flag for real Swoole uploads. Valid files therefore
  use `rename()`, just like `Hypervel\Http\File`. Have `File::move()` call a shared rename
  helper in `FileHelpers`. Only `UploadedFile::move()` checks
  `$this->isValid() && ! is_uploaded_file($this->getPathname())` before using that helper.
  Delegate invalid and genuine PHP uploads to `parent::move()`. This preserves native upload
  checks without copying Symfony's private test flag. Both overrides must keep
  `move(string $directory, ?string $name = null)` returning Symfony's `File`. Declaring `self`
  on Hypervel's subclass would narrow the inherited return type.
- Reuse `getTargetFile()` for validation and naming and keep the final chmod. Wrap the default
  Symfony file as `new File($target->getPathname(), false)` so chained moves stay protected
  without another existence check. Preserve custom targets returned by overrides.
- Run only `@rename()` inside Guzzle's `ErrorScope(E_WARNING)`. Raise `guzzlehttp/psr7` in
  `src/http/composer.json` to `^3.6.2`. This keeps the native reason that `@rename()` loses
  and forwards unrelated warnings. The scope captures silenced warnings. Suppression keeps the
  boolean available if Hypervel handles the warning instead. Other handlers can still interfere.
  On false, throw Symfony's `FileException` with both paths and the stripped `getError()`
  message when present.
  Never borrow `error_get_last()`. Propagate thrown errors and cancellation.
  Trust the boolean even when a cross-device copy warns about ownership or mode but completes.
  A missing source cannot prove success. It can disappear before the call even if the target exists.
- Cover success, failure, chained moves, Swoole and fake uploads, invalid uploads and the
  warning-with-success case. Test that the caller and sibling both retain their own errors.
  Include a missing source with an existing target.

### Keep cross-device moves from changing worker permissions

- Keep native moves. Track the Swoole fix for overlapping cross-mount moves that can
  leave the worker's umask at `077`.
  Until a fixed release, keep the `server.settings.upload_tmp_dir` mitigation internal.
  A private directory on the destination mount avoids the affected upload path. No framework
  workaround or public setup guidance is needed.
- Checking device numbers in PHP adds two filesystem lookups to ordinary
  moves and misses bind mounts of the same filesystem. Verify the fix against both layouts
  before raising the affected packages' and development root's `ext-swoole` minimum to the
  first fixed release.

### Keep atomic replacements on the destination mount

- Fix `Filesystem::replace()`, `publishGrpcHealthProtocolFile()` in
  `src/grpc/resources/proto/sync-health-protocol.php` and `publishAaguids()` in
  `src/passkeys/scripts/sync-aaguids.php` independently of the runtime fix. If file creation
  fails, even on a writable but full disk, `tempnam()` can fall back to the system temp
  directory. Across mounts, even plain PHP's `rename()` can then truncate the original before
  the copy succeeds. Rerunning the gRPC sync cannot recreate lost README text.
- At the start of each existing `try`, before writing, compare the temp file's directory
  with the intended directory. If the paths differ, compare with the intended directory's
  `realpath()` to allow relative and symlinked paths. Reject a fallback with the existing
  publication error and remove the temp file. Keep permission changes after the write.
- Extend the unwritable-directory coverage with a writable existing target on a different
  filesystem from the fallback directory. Check rejection, unchanged contents and cleanup
  for all three publishers. Reuse the scenario, isolate paths per test worker, and skip only
  where permissions or mount availability prevent reproduction.

### Logging in optional integrations

- **Scout Typesense.** With debug logging, the SDK's `ApiCall::getNode()` uses raw Monolog on
  stdout. A sibling warning can be swallowed and a log record repeated. Use the
  [logger injection seam](https://github.com/typesense/typesense-php/pull/113) in `^6.1.1`.
  In `ScoutServiceProvider`, preserve a supplied logger and the SDK's invalid-option checks.
  Otherwise consume `log_level` (default warning) when building a `typesense` Monolog logger
  with Hypervel's safe stdout stream handler. Disable Monolog's shared loop detection on
  this dedicated logger. Overlapping writes otherwise look recursive and lose records.
  Avoid extra framework log events. Honor `connection_timeout_seconds` on Scout's default
  Guzzle client and set the test trait's two-second connect timeout directly on Guzzle.
- Allow a per-attempt total `timeout` for Scout's default Meilisearch and Typesense clients and
  `connect_timeout` for Meilisearch. A stalled response can otherwise hold an import indefinitely.
  Use nullable integer seconds. Omitted or null settings preserve Guzzle defaults so long uploads
  do not start timing out and replaying writes. Document how retries affect the total wait.
- SDK 6 also [adapts to Typesense 30](https://github.com/typesense/typesense-php/pull/107),
  the server line in Scout CI. Update root development requirements and the Scout and Foundation
  suggestions to `^6.1.1`. Record the SDK minimum in `src/scout/DIFFERENCES.md`.
  Only `src/scout/composer.json` needs a conflict with `typesense/typesense-php <6.1.1`.
  The SDK remains optional. Framework does not require Scout and Foundation's test trait
  does not need logger injection. Declare Scout's direct dependencies on
  `hypervel/log` and `monolog/monolog`. Foundation already requires both. Verify the major upgrade
  against Scout operations, `InteractsWithTypesense`, split installs and the CI server. Check
  consumers of changed synonyms, curations and analytics APIs. Without network access, check
  that each debug record appears once, the default level, custom loggers and sibling warnings.
- In the Scout section of `src/docs/porting-from-laravel.md`, flag the move from Laravel Scout's
  suggested SDK `^4.9` to `^6.1.1` and the three API changes for direct SDK users. On Typesense 30,
  use `enable_curations` and `curation_tags` instead of `enable_overrides` and `override_tags`.
  The server ignores the old keys and defaults to enabled. Preserve Laravel's public
  `buildSearchParameters()` output and option precedence. Verify an explicit
  `enable_curations=false` reaches the server without adding a per-search translation layer.
- With Scout's Guzzle client, 6.1.1 retries returned 5xx responses that 5.2 reported immediately.
  Check exhausted retries and one write with controlled responses. For example,
  a configured `import_action=create` can succeed before a 5xx reply and fail on retry because
  the ID exists. Default upsert alone misses this. Verify 4xx and cancellation stop retries.
  Keep node failover. Document `num_retries`, `retry_interval_seconds` and the risk of
  replaying a write in `src/docs/scout.md`. Defaults allow four attempts and three one-second waits.
- Until the SDK stops retrying canceled requests, wrap only Scout's default Guzzle client
  in a PSR-18 adapter. Preserve ordinary failures. For cancellation throw a non-retryable
  `TypesenseClientError` with the original cause. Mark direct cancellation with
  `ShouldntReport` and keep real cleanup failures reportable. Test one attempt, cancellation
  detection and reporting. Explain that application catches and custom reporters can see
  the wrapper and custom HTTP clients remain responsible for cancellation.
- **OpenTelemetry.** The `console` exporter can write in any worker. SDK `StreamTransport` throws
  on another coroutine's warning during stdout writes. In `ConsoleExporterFactory`, pass a small
  `Hypervel\OpenTelemetry\Exporters\ConsoleTransport` implementing `TransportInterface` by named
  `transport` argument to each SDK console exporter.
  Keep SDK serialization and defaults, including metric temporality. Give each exporter its own
  transport so shutting one down cannot close another's stream. Open and write without
  changing the handler. Preserve JSON content type, open failures, short writes, success/error
  futures, cancellation, flush, shutdown and closed behavior. Require `open-telemetry/sdk ^1.16`
  in the split package and development root. Version 1.15 lacks the metric transport argument.
  Verify against 1.16.0 and the current release, including the older factories' registry defaults. Exercise
  logs, spans and metrics, including a concurrent warning during a real hooked write.

### Debug dumps

The registered CLI and HTML handlers reuse a mutable `VarCloner`. A nested dump from
`__debugInfo()` can clear the outer cloner's previous handler even in plain PHP. Clone the
configured template for each invocation. Test forwarding before and after the nested dump,
custom casters, and overlapping exception source reads. Telescope's watcher already creates a
fresh cloner. Keep dumper lifetime unchanged. Cloning does not isolate PHP's global handler stack.

## Dependency fixes to explore

For each candidate, check current releases, open diffs, closed discussions and maintainer decisions.
Require a useful fix for the library itself with real failures and ordinary PHP controls. Prefer
return values or an existing safe API. Where warning text matters, prove local capture preserves
diagnostics, masks, delegation and cleanup. Use [Guzzle #909](https://github.com/guzzle/psr7/issues/909)
and `ErrorScope` as a comparison. Stack filtering can forward unrelated warnings but still pushes
and pops the shared stack. Test mixed, out-of-order overlap with a non-cooperating handler before
claiming isolation. Never substitute stale global error text or add a Swoole dependency upstream.

Start with Mailer and Process because their waits can span network handshakes or subprocess
runs. Prepare both handoffs and bring any remaining exposure to the owner together. Test
forwarding unrelated warnings. For Symfony Process, Mailer, Finder and HttpFoundation, first
try checking the file where the operation raised the warning. A message prefix can also match
an unrelated caller. Even the file cannot distinguish two calls from the same library site.
Test overlapping failures there, including correct SMTP host names. Compare stack-based capture
for ambiguous calls and custom stream wrappers that warn from a different file. Check masks
when delegating directly to a previous handler. Reject changes that lose errors.

- **Symfony Process.** `UnixPipes::readAndWrite()` covers a single `stream_select()` to recognize
  interrupted calls. Its handler swallows sibling warnings during repeated waits.
  [#69287](https://github.com/symfony/symfony/pull/69287) protects exceptional cleanup only.
  Investigate keeping the warning local to the current select call. `AbstractPipes::$lastError`
  can pick up a sibling's message and the false return alone cannot distinguish EINTR from
  other failures. Check the newer poll path and its fallback, where `UnixPipes` installs the
  handler but `AbstractPipes` calls `stream_select()`. Preserve EINTR retry, timeouts, callbacks, output,
  cancellation, nonblocking reads and CPU use. Exercise `run()`, `waitUntil()` and blocking iteration. Distinguish
  these from merely starting a child. Trace Hypervel Process and pools, process concurrency,
  scheduling, queue/Horizon and MCP stdio in workers that actually overlap. Private pipe creation
  rules out simple injection. Do not port Process or replace waits with polling.
- **Symfony Mailer.** Reproduce both SMTP connect and STARTTLS with local peers through
  `MailManager`. A sibling can receive `TransportException`. Test failures before connect where
  the socket error outputs alone are insufficient, and crypto failures where a boolean loses the
  cause. Preserve diagnostics from [#32211](https://github.com/symfony/symfony/pull/32211) and
  [#43238](https://github.com/symfony/symfony/pull/43238). `SocketStream` is final and Hypervel
  uses the DSN factory. Check explicit failure handling when `stream_socket_client()` returns
  false without a converted warning. STARTTLS already checks false. Injecting an arbitrary
  `AbstractStream` misses socket-specific DSN options and changes the transport description to
  `smtp://sendmail`. Avoid a parallel SMTP implementation.
- **Symfony Finder and HttpFoundation.** `Filesystem::files()` and `allFiles()` expose Finder's
  `SplFileInfo`. Reading `getContents()` can swallow B's warning. Seek a fix at the read itself
  without wrapping every listing entry. Explore the corresponding move operations upstream,
  including native uploads. Protect meaningful failure messages and warning-with-success results.
  See [#27236](https://github.com/symfony/symfony/pull/27236) on shared error state.
- **Symfony VarDumper.** Use nested plain PHP dumps to demonstrate lost forwarding. Try saving
  and restoring the outer filter, previous exceptions and handler on re-entry. Separately test
  overlapping yielding casters. A nested-state fix alone cannot establish safety across coroutines.
- **Nyholm PSR-7 and OpenTelemetry PHP.** Use the upload and stdout reproductions for short
  handoffs. Preserve [Nyholm #252](https://github.com/Nyholm/psr7/pull/252) read failures,
  including partial reads with warnings, and SDK stream errors and future behavior.
  Address failed log exports, log transport lifecycle and mislabeled metric scopes in
  the SDK separately. Keep SDK exporters and serialization in Hypervel.
- **Typesense PHP.** Narrow the general exception catch in `ApiCall::makeRequest()` to
  PSR-18 client errors. Keep HTTPlug 1 support and HTTP status handling. Prove an unrelated
  exception escapes unchanged on the first attempt without marking the node unhealthy.
  Verify transport failover and cancellation before removing Scout's adapter.
- **Monolog.** Include the raw `StreamHandler` failure from Typesense in a handoff. Check for
  an existing upstream fix before proposing a change. Preserve real write failures and retries.
  Hypervel's logger replacements do not cover SDKs that instantiate Monolog directly.

For any remaining material exposure, compare a fixed release, supported integration seam and
workload isolation. A dedicated single-task process can isolate a blocking dependency. Queuing it
to another concurrent worker alone cannot. If no clean fix preserves the contract, bring the owner
the affected workload, evidence, alternatives and recommendation. Documentation alone does not
resolve a verified failure.

## Verify and explain the result

- Check the affected APIs across split components, Hypervel's Guzzle and promises repositories,
  private packages and apps. Preserve safe Monolog mappings. Do not rewrite non-yielding Reverb
  table or Guzzle inflate operations. On dependency updates, inspect handlers around hooked calls,
  callbacks and lazy I/O. A blanket PHPStan ban would flag safe synchronous calls and miss vendor
  behavior.
- Run focused tests before and after, then the components verification workflow sequentially,
  including `composer analyse` and `composer lint:fix` at the review boundary. Validate affected
  app and split-package installs. Review allocations and lifecycle costs on the normal path.
  Seek owner approval before any meaningful performance regression or benchmarking.
- Explain the risk and supported alternatives in `src/docs/coroutines.md`. Use a concrete
  overlap and distinguish isolated execution from concurrent workers. Add a short link under
  “Coroutine-Aware Dependencies” in `src/docs/porting-from-laravel.md` so porters know to check
  temporary handlers around formerly blocking I/O. Correct the obsolete #6549 assumption in
  `docs/todo.md` while retaining unresolved requirements. Report which paths are protected,
  which need a dependency release or owner decision, and the limit for other Composer packages.
