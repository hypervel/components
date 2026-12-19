# Explicit Swoole transport for Hypervel's HTTP client

## Goal and approvals

Give short, buffered HTTP/1.1 calls to known services a faster transport without changing how applications prepare requests, observe them or handle failures. Target stock Swoole 6.3.2 and the installed Hypervel Guzzle 8 and Promises 3 forks. Work from current `0.4` in `components-http`. Use the old branch only for reference and reusable tests. Its dual-Guzzle support, automatic selection, object-pool ownership, AOP and documentation layout are obsolete.

The owner approved explicit transport selection, the low-level Engine redesign, the separate Guzzle hook for Sentry redirects and treating incomplete transfers as `ConnectionException` even after 4xx/5xx headers (§5). Otherwise preserve Laravel's HTTP API, named arguments and extension points. Performance acceptance depends on measuring the finished code. The transport itself requires no upstream changes, new dependencies, fork hooks or process-wide handler replacement.

## Public behavior

```php
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Inertia\Inertia;
use Hypervel\Support\Facades\Http;

// During application boot.
Http::registerConnection('catalog', [
    'base_uri' => 'https://catalog.internal/',
    'transport' => 'swoole',
    'max_idle_handles' => 16,
]);

// During a request.
Http::connection('catalog')->get('products');
Http::connection('catalog')->transport('curl')->sink($path)->get('export');
Http::transport('swoole')->post($url, $data);

Inertia::configureSsrRequestUsing(
    fn (PendingRequest $request) => $request->transport('swoole'),
);
```

- Add `PendingRequest::transport(string $transport): static` and registered connection key `transport`. Accept exactly `curl` and `swoole`. Fluent selection wins over the preset. Omission uses today's cURL path, including its streaming and Guzzle fallbacks. No `auto`, global switch or retry through a different transport. A server's response cannot be predicted from a request and replay can duplicate writes.
- Scope fluent state to the pending request. Reject raw `transport` in global options, per-call connection config, `withOptions()` and send options via `ReservedOptions`. Strip it alongside handler options in `Factory::getConnectionOptions()`. Preserve current per-call replacement of the request preset. Handler policy still belongs to the registered name.
- Reject explicit fluent transport plus `setHandler()` or `setClient()` when the second setter runs, in either order. Without a fluent selector the caller's handler or client still supersedes a named preset. Keep existing custom-client option semantics.
- Leave `async()` order-independent. Reject a final native async selection synchronously at dispatch, before `makePromise()`, and when building a stack directly. `buildClient()` already delegates to `buildHandlerStack()` unless given a custom client. Allow `Http::connection('catalog')->async()->transport('curl')->get('products')`. Use `parallel()` for concurrent synchronous calls.
- Keep `pool`, `max_host_connections` and `max_total_connections` rejected. Use `max_idle_handles` for retained native clients per handler (default 32, integer ≥ 0, zero disables reuse). Active requests remain elastic. Reject `max_idle_multi_handlers` and non-`NONE` sharing on native presets and when selecting native on a cURL preset. Validate handler settings at registration and incompatible overrides at resolution. Preserve existing cURL defaults and validation.
- Leave Inertia's default unchanged. Its named `inertia-ssr` connection supplies 2 s connect and 5 s total limits by default. The configurator lives in coroutine-local `InertiaState`. Set it before render, health or shutdown in each context that needs it. Keep direct Guzzle/SDK clients, PSR-18 discovery and ClickHouse's direct cURL transport unchanged. ClickHouse relies on unknown-length uploads, incremental responses and partial-send evidence.

## 1. Own the native client in Engine

Replace inheritance in `src/engine/src/Http/Client.php` with private composition, following Engine V2's ownership pattern but retaining lazy connection. Inherited methods and public Swoole properties allow a caller to bypass request reset and exclusive use. No framework production consumer of that inherited surface was found. Recheck all consumers, including aliases and wrappers in both repositories, before editing. Move tests specifically about Swoole's API to native fixtures and keep their coverage. Adapt Engine consumers to the contract.

Keep the existing `request()` signature and raw response getters. Use `__construct(string $host, int $port = 0, bool $ssl = false, array $settings = [])`. Preserve Swoole's port zero default (80 or 443 according to SSL). Reject ports outside 0–65535 with `InvalidArgumentException`. Update `src/contracts/src/Engine/Http/ClientInterface.php` and implementation together for `set(array $settings): void` (previously bool), `close(): void`, `isConnected(): bool` and `getStats(): array`. Keep deferred send/receive private. Engine owns native state and errors, with no dependency on HTTP, Guzzle, ObjectPool or Waiter.

- Limit immutable settings to the TLS inputs below. Accept only `connect_timeout`, `timeout` and `body_decompression` in `set()`. Validate types and ranges, preserve direct Engine defaults when omitted and translate explicit zero limits to native `-1`. Apply all effective transfer settings on reuse because Swoole merges settings. Fix `keep_alive=true`, `http_compression=false`, `collect_stats=true` and `max_retries=0`. Never set removed `lowercase_header`. Guzzle owns Accept-Encoding and retries.
- Guard native I/O outside coroutines and fail on overlapping requests or mutation during I/O. Claim the client before any yield. Replace method and headers every time. For empty contents clear `$native->requestBody = null`. Swoole honors an explicit zero length in this path, whereas `setData('')` adds Content-Length even on a bodyless GET and `setData(null)` throws. Otherwise use `setData($contents)`. Use deferred `execute()` and `recv()` for one exchange. Clear busy state in guaranteed cleanup. Do not let a second caller close or reset another request's socket.
- Reset the native cookie jar to `null` before each send and clear it before reuse. Add a short comment explaining that `setCookies([])` emits an empty Cookie field on 6.3.2. Only the prepared request supplies cookies. Never retain a previous response's Set-Cookie for the next caller.
- Return actual protocol from `stats['http_version']` (1 means 1.0, 2 means 1.1) even for an HTTP/1.1 request. Reject other request protocols. Normalize scalar header values to lists, retaining existing lists including repeated Set-Cookie. Names are lowercase by design. Swoole exposes no custom reason phrase, so use the PSR factory convention.
- Keep `HttpClientException` for native transfer failures, preserving code, message and cause before closing. Keep invalid settings and busy-state errors distinct. Reset stats at the start of the owned attempt. In `finally`, even on cancellation, snapshot scalar facts for `getStats()` before clearing native properties. Retain `pretransfer_time` when present and a failed operation's negative `statusCode` as `failure_status`. This keeps HTTP/1 failure details off the shared HTTP/2 exception API.
- Drop native references to request headers/body, response body/headers, cookies, Set-Cookie and stats. Make idle `close()` idempotent outside a coroutine too. Swoole's close-before-connect error must not replace the request failure.

### Unexpected event streams

A buffered request can receive a finite event stream. [Swoole's HTTP/1 client](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_client_coro.cc#L572-L629) hands the socket to PHP for a 200 response to a non-HEAD request with no Content-Length or Transfer-Encoding, a single text/event-stream media type (case-insensitive, trim trailing HTTP whitespace before parameters), and absent or single empty/identity Content-Encoding. Match those conditions against the native scalar/list representation. Framed or compressed events follow normal receive.

After a handoff, read `$client->socket->recvWithBuffer()` to EOF under the same deadline. It includes bytes already read with the headers. Distinguish false, cancellation and empty-string EOF. Always close and retire that connection, including on empty content. Returning it as connected produced an empty success then EBUSY on the next request. Avoid a PHP write callback on every ordinary response.

## 2. Integrate at the bottom of the existing Guzzle stack

In `src/http/src/Client`, add a dedicated invokable `SwooleHandler` alongside `CurlStreamingHandler`. Keep selection in `Factory` and `PendingRequest::buildHandlerStack()`. Use the existing named and default accessors for presets, with an internal path for explicit overrides. Cache lazily per logical connection and mode, including unnamed requests. Distinguish unnamed from every legal connection name. Return the same callable for repeated use, including `getConnectionHandler()` used directly with a Guzzle stack. Standalone `(new PendingRequest())->transport('swoole')` uses the same async, policy and pin guards with zero idle retention.

- Keep the normal path through `createConnectionHandler()`, `Guzzle\HandlerFactory::create()` and `CurlStreamingHandler::wrap()`. It incurs no native validation, allocation, timers or stats wrappers. Build only the selected handler. Never put transport policy into Guzzle options or attach request state to a shared handler.
- Keep request-specific middleware, cookie jars, redirects, fakes, recording, request events, callbacks and idle database release in their existing order. Guzzle global middleware covers Sentry and Telescope. OpenTelemetry uses HTTP factory middleware. Preserve propagation, opt-outs, retries and one logical observation where applicable. Do not reinstall instrumentation.
- In `buildHandlerStack()` use the resolved mode to install the native guard at the existing position immediately before `destination_policy`, behind stubs. Reject active policies and raw cURL pins there, including middleware additions, before resolution or `newIsolatedHandler()` substitution. Keep the streaming precheck, pinning, proxy checks and isolation intact on cURL. Revalidate the final prepared request at every physical hop in the native handler, including redirects and raw Guzzle use.

### Supported transfers

Use one explicit option classification in the handler. Fail closed on unknown keys, active unsupported options or incompatible request metadata before borrowing or sending. Name the offending option or feature and suggest `transport('curl')` without printing values. Keep Guzzle's own input validation. Reuse its installed helpers where they own the semantics and exercise those calls on dependency updates.

| Concern | Native handling |
| --- | --- |
| Context and URI | Require a coroutine and `synchronous === true`. HTTP(S) only, HTTP/1.1, valid host, no userinfo. Refuse outbound Upgrade requests and CONNECT tunnels before sending. Apply `HostValidator` and `Protocols::normalize()`. Respect the actual allowed schemes. Use the prepared request target, including query. |
| Guzzle-owned | Preserve redirects, HTTP errors, cookies, IDN, query, headers, JSON, form and body preparation, request/URI factories and version. Allow the fork's `map_request` option without invoking it again. `retries` counts middleware attempts and must never configure native retries. Check the resulting PSR message even when the original option was consumed. Accept prepared basic auth. Reject auth requiring transport support. |
| Framework and internal keys | Allow `handler`, `base_uri`, `__redirect_count`, `hypervel_data`, `hypervel_prior_sends`, `hypervel_trace`, `hypervel_trace_propagation`, `sentry_enabled`, `telescope_enabled`, `telescope_tags`. No blanket prefix exemptions. |
| Bodies | Empty or known-size seekable memory/temp bodies, including JSON and forms. Reject multipart, file uploads, unknown length, nonseekable streams, active Expect and all Transfer-Encoding before framing removes the field. Guzzle adds Expect at ≥1 MiB by default. Document explicit `'expect' => false` when appropriate for the service. |
| Headers | Preserve prepared Host as one canonical `Host` field, including virtual hosts and bracketed IPv6 with port. Use the bare IPv6 address for the socket. Combine Cookie values with `; `. Reject repeated non-Cookie request fields rather than silently changing their meaning. Never forward proxy credentials to an origin. |
| Proxies and connection controls | Check `ProxyEnv::resolveProxySelection($uri, $options['proxy'] ?? null)->hasProxy()` including environment and bypass rules. Reject actual proxies, `proxy_tls`, raw cURL options, `force_ip_resolve`, `crypto_groups` and explicit multiplexing other than NONE. |
| Streaming and callbacks | Reject stream, stream context, read_timeout, sink, on_headers, on_trailers, progress and debug. Support on_stats, response and stream factories, decode_content, delay, timeout and connect_timeout. Preserve meaningful false/zero settings. |

Use Guzzle's length checks, normalized headers and rewind rules on each attempt. Reject nonzero HEAD Content-Length because Swoole rewrites it. Skip body access for HEAD.

```php
$sendBody = $request->getMethod() !== 'HEAD';
$framing = RequestFraming::analyze($request, $sendBody);
$headers = $framing->request->getHeaders();
$contents = $sendBody ? $framing->materialize() : '';
```

For TLS use `TlsVersion::ordinal()` and `assertRange()` to validate PHP client constants and ranges. The default HTTPS minimum is TLS 1.2. Map the permitted interval to `ssl_protocols`, including 1.3 with a 1.2 minimum. Never pass PHP client constants straight through. Plain HTTP validates supplied bounds without an implicit TLS floor or TLS identity. Support verification on by default, explicit false and a CA file (`ssl_cafile`). Set both `ssl_verify_peer` and `ssl_verify_host` explicitly, with the URI host for `ssl_host_name`. Verified IP certificates failed without explicit host verification. Support a matching unencrypted PEM pair via `ssl_cert_file` and `ssl_key_file`. Reject unsupported forms, types and passphrases. Never downgrade verification or reuse a connection across different TLS settings.

## 3. Reuse connections within a bounded handler

Use the matching idle-list pattern from `CurlStreamingHandler`. Each entry owns only a client and its physical identity. Compare normalized scheme, lowercase connection host, effective port and the complete immutable TLS configuration, including peer name, verification, trust paths, certificate/key and effective protocol mask. Use direct comparison of normalized values. Never key by body, headers, delay or transfer timeouts. Avoid per-request configuration serialization, a global pool registry or an unbounded map keyed by origin.

1. After request preparation and delay, take the newest matching idle client and remove it before any yield. Otherwise create a lazy client. No shared active client, hard concurrency limit or capacity wait. Use bounded `parallel()` for caller-controlled concurrency.
2. A successful, complete exchange can return only a clean connected client to a live handler. On failure, cancellation, unread bytes, protocol switch, handoff or uncertain state, discard. Settle ownership exactly once before invoking user callbacks, including stats. At capacity evict the oldest idle entry. A zero limit closes on return.
3. Native response storage retains its high-water allocation even when the PHP body is cleared. Start with a private 1 MiB decoded response retention cutoff, closing after larger responses. This never limits response size. Verify against RSS, idle heap and repeated large transfers before settling the cutoff. Raw string uploads use vectored writes and do not justify the same cutoff. Check actual retained buffers after large inputs.
4. Evict both handler variants for a replaced name and all variants on `forgetConnectionHandlers()`. Preserve cURL's existing reference lifetime. Detach native handlers before explicitly closing them, reject stale calls and close late returns without interrupting current borrowers. Preserve `BootOnly` on configuration and `BootOrTestsOnly` on forget. Reuse the resolved-factory check in `HttpServiceProvider` for pre-fork cleanup and release native idle clients on `OnWorkerExit` without resetting cURL. Verify test teardown and manual factory cleanup. No generic ObjectPool lifecycle changes.

## 4. Enforce deadlines and preserve cancellation

Use one total budget per physical transfer, including reconnection and upload. Apply Guzzle delay in milliseconds via `Sleep` before acquiring a client. Follow the existing `CurlStreamingHandler` cancellation check around sleep, including clearing a stale last error. Reuse the fork's `Timeout::toMilliseconds()` validation. Honor Hypervel's 10/30 s defaults and raw Guzzle's omitted 60 s connect and unlimited total. Zero disables that limit. Use a monotonic deadline, fail immediately on exhaustion and use native `-1` for unlimited waits. Never pass an exhausted budget as zero to a native operation or join.

The HTTP handler owns the deadline. Only native I/O runs in the child. Keep PSR preparation, Guzzle promises, callbacks, statistics and response construction in the parent. With both limits disabled call Engine directly. Otherwise use the existing Waiter with a fresh child context and strict termination.

```php
$raw = $waiter->wait(
    $exchange,
    timeout: $remainingSeconds, // -1 when only the connect limit applies
    waitForChildTermination: true,
);
```

- Start the clock after delay, before the exchange. Cap each native timeout by the applicable remaining budget. Use unlimited waits only where no limit applies. Pass the remaining total to Waiter. Recheck the monotonic deadline before declaring success, including a child that never yielded. No pending promise owns a socket.
- When a finite connect limit expires earlier, arm one timer inside the owned child covering resolution, TCP and TLS. Fail immediately if the remaining budget is exhausted. Round positive remainders up to whole milliseconds for `Timer::after()` (minimum 1 ms). At expiry call `EngineCoroutine::cancelById($childId, throwException: true)` only while still establishing. Check live `isConnected()` at expiry, never a cached preflight result. Mark expiry before cancellation and clear the timer on every exit. A slow upload or response on a connected socket is governed only by the total.
- Waiter wraps independent child cancellation in `ChildCancellationException`. Translate only the marked connection timer's interruption into a connect timeout. For an expired total, use this attempt's `pretransfer_time` (set just after connection) or completed send as evidence of establishment. Native cleanup can already have set connected to false. Preserve `ChildTerminationTimeoutException` separately from ordinary `WaitTimeoutException`.
- Use `Coroutine::causedByCancellation()` and `preferCancellation()` as appropriate. Preserve the original caller cancellation through delays, joins, native waits, cleanup and throwing stats. No retry, synthetic connection failure or successful result on cancellation. Detect native canceled waits at the failing operation using actual error and coroutine state. Discard only after the child has terminated. Keep independent child cancellation and cleanup failures distinct from caller cancellation.
- Phase-only timers are insufficient. A 350 ms deadline stopped a 240 ms TLS handshake plus a 240 ms response. A shorter connect limit alone missed TLS. Even a client reporting connected reconnected inside [keep_liveness()](https://github.com/swoole/swoole-src/blob/v6.3.2/ext-src/swoole_http_client_coro.cc#L1173-L1190). With individual 200 ms limits, a 140 ms lookup and 140 ms handshake allowed `execute()` to succeed after 283 ms. A check after send cannot undo a late write.

## 5. Translate results at the Guzzle boundary

- Honor the configured response and stream factories. Preserve binary data, duplicate response fields, conventional reason phrases and actual protocol. Validate response framing with the fork's header utilities where applicable. Never invent partial status or body evidence after a native failure. Swoole replaces status on truncation, though some headers can remain.
- Preserve prepared Accept-Encoding. Refuse it before sending on builds without `SWOOLE_HAVE_COMPRESSION` because Swoole drops the field. For `decode_content=false` keep bytes and headers unchanged. For true or a string enable native decoding. Never infer decoding from a header alone. Check gzip/deflate via `SWOOLE_HAVE_ZLIB`, br via `SWOOLE_HAVE_BROTLI` and zstd via `SWOOLE_HAVE_ZSTD` when defined. On 6.3.2 a zstd-enabled build lacks that flag. In its absence check only on first zstd use per handler via safely buffered `(new ReflectionExtension('swoole'))->info()`, recognizing a version or enabled. Restore the caller's output buffer level. No startup probe or mutable process cache.
- Match Swoole's `prepare_content_decoding()` across field lines, ignoring empty comma elements and trimming HTTP whitespace. Treat absent, empty and identity as unencoded. Skip decoding on HEAD, 101, 204 and 304. When decoding is requested, fail on unknown (including x-gzip), unavailable, layered, corrupt or incomplete codings. Swoole can silently pass through unknown single codings. Only move actual decoded metadata to `x-encoded-content-encoding` and `x-encoded-content-length`, removing the corresponding live fields. Test raw and decoded calls on the same connection.
- If Swoole completes an unexpected 101, return its status and headers with an empty body as a terminal HTTP/1.1 response. Engine closes that socket before returning so even direct users cannot reuse it or consume upgraded bytes. A native handshake failure remains a transfer failure.
- Swoole 6.3.2 folds intact HTTP/1.1 trailers into ordinary headers and can produce invalid keys on fragmented trailers. There is no reliable way to separate them after parsing. Select cURL for services using trailers. Reject `on_trailers`, fail a malformed native response as a transfer error, retire the client and never replay via cURL. Keep errors from custom PSR factories distinct. Do not build a second HTTP parser.
- Return Guzzle fulfilled/rejected promises already settled, after releasing the client. Use `UnsupportedTransportException extends \InvalidArgumentException implements GuzzleException` for strict refusal, preserving PSR-18 client exception handling. Guzzle's concrete invalid-argument class is final. At the raw handler return a rejected promise. Keep setup, lifecycle, programming and callback errors distinct. Do not swallow caller cancellation.
- When `on_stats` is present emit `TransferStats` once per real attempt, including failure, with actual request, response when complete, useful native evidence and `transport=swoole`. Copy facts before returning the client. Replace deferred Swoole's send-only `total_time` with elapsed seconds through receive. Never mark fakes, validation refusals or custom handlers as native.

| Failure | Guzzle exception |
| --- | --- |
| Native `SWOOLE_HTTP_CLIENT_ESTATUS_CONNECT_FAILED` with `SOCKET_ETIMEDOUT` or `SWOOLE_ERROR_DNSLOOKUP_RESOLVE_TIMEOUT`, or either deadline expiring during establishment | `ConnectTimeoutException` |
| Other DNS, TCP or TLS establishment failure | `ConnectException` |
| `SWOOLE_HTTP_CLIENT_ESTATUS_REQUEST_TIMEOUT`, send/read timeout or total deadline after establishment without a complete response | `NetworkTimeoutException` |
| Reset, premature EOF, malformed native response or decoding failure without usable response | `NetworkException` |
| Actual transfer failure with response evidence supplied by Guzzle | `ResponseTransferException` family, including `ResponseTimeoutException` |

[Laravel's exception handling](https://github.com/laravel/framework/pull/55937) uses response presence to identify HTTP errors. Guzzle 8 can attach a response after just the headers. A truncated 4xx/5xx currently becomes a normal HTTP error or even an async response. Laravel [documents timeouts](https://laravel.com/php/docs/13.x/http-client#timeout) as connection failures.

In `PendingRequest`, exclude only the `ResponseTransferException` family from complete-response handling in `responseFromException()`, `handlePromiseResponse()` and any direct branches. Route incomplete transfers through the connection-failure path with the original exception as previous so callers can still inspect available status and headers. Record no complete response. Preserve retry policy, events, async settlement and ordinary `ResponseException` behavior for on_headers, sink and redirect callbacks. Exclude strict transport refusals from both retry paths before predicates or delay just like destination-policy failures. Keep generic invalid-argument retries, redirect callbacks receiving null and method capture.

Apply the same complete-response distinction in Sentry's `HttpClientIntegration` (catch and promise rejection) and Telescope's `ClientRequestWatcher` (rejection). Both can present a truncated 200 as success. Use their existing no-response paths for `ResponseTransferException`, retaining request, timing and original failure. OpenTelemetry already calls `completeFailure()` for these rejections.

### Trace propagation across redirects

Guzzle global middleware runs once before `applyOptions()`. Per-call headers can overwrite injected baggage. A listed host redirecting to an unlisted one carries the generated trace with it. Patching header options alone leaves that defect. `on_redirect` cannot change the next request, Hypervel-only middleware misses SDKs and shared stack mutation crosses requests.

Add one optional `RequestOptions::MAP_REQUEST` (`map_request`, callable from PSR request to PSR request) in `hypervel/guzzle`. Keep it independent of Hypervel and Sentry. No registration or shared state.

- Reject non-callable client options synchronously via `assertIfPresentAndNotCallable()` in `Client::assertRequestOptionTypes()`. Guard invocation with `isset`. Call one shared helper inside `Client::transfer()`'s `try` before `assertRequestProtocolVersion()`, leaving `applyOptions()` outside. Invoke it again in `RedirectMiddleware::checkRedirect()` after `on_redirect`, before recursion.
- Require a callable even for standalone redirects. Require a `RequestInterface` result and reject changed URIs with Guzzle's `InvalidArgumentException` so protocol and origin checks remain valid. Compare URI identity first, then serialized values if distinct. Mapper exceptions and invalid results reject the async promise on either hop. Synchronous calls throw through `wait()`. Preserve callback errors unchanged.

Use the fork's current release branch and guide for tests, option types, documentation, review and release. Verify initial and redirected requests, invalid callbacks/results, thrown exceptions and unchanged redirect protections. After the approved release, use Composer to require it at the components root and align split manifests requiring the fork. Leave Promises unchanged.

In `instrumentRequests()`, keep the `sentry_enabled` opt-out first. Start the sampled `http.client` span before deriving outgoing values. The remote transaction must descend from that client span. Never install it on the hub, even temporarily. Keep propagation active without local recording, respect `trace_propagation_targets` and cover header preparation with the same failure cleanup as dispatch so the span finishes once.

```php
$traceparent = $span?->toTraceparent() ?? getTraceparent();
$baggage = $span?->toBaggage() ?? getBaggage();
```

Capture the SDK client's target list once. Skip propagation without a client or with an empty list. A null list allows every host. Compute the values once per logical request, even when the initial host is unlisted and a redirect may qualify. Skip empty values independently. An external propagation context can yield two empty strings, requiring no Sentry mapper.

- On each hop undo only Sentry's own additions, run any caller mapper, then inject for a matching host. When targets are restricted or a caller mapper exists, keep before/after values only for fields Sentry changes in this logical request. Restore caller values or remove generated fields only on an exact match. Preserve the original pair across unlisted hops and changes to later hops' baggage. An outer Guzzle retry replays the already mapped initial request, so its next redirect needs the same cleanup. Never retain a request or read the hub again on redirect.
- For nonempty Sentry baggage, preserve other vendors' comma-separated members and replace only `sentry-` members, matching the SDK's `GuzzleTracingMiddleware` without copying its private method.
- OpenTelemetry's later `PsrRequestHeadersSetter::set()` can overwrite the whole field. Only when writing baggage over existing baggage, merge by exact, case-sensitive member key before `=`, trimming surrounding HTTP whitespace. Incoming values replace matching keys. Preserve unrelated members and their metadata verbatim. Both integrations emit a single field and skip parsing absent baggage. Keep ordinary replacement for `traceparent`, `tracestate` and other fields.

## 6. Verification and documentation

Build each coherent change with its tests. Inspect existing cases before adding any. Preserve meaningful coverage in `tests/Engine/HttpClientTest.php`, `tests/Integration/Engine`, `tests/Integration/HttpServer/RequestConversionTest.php` and `tests/Http`. Use the [old branch's fixtures and tests](https://github.com/hypervel/components/tree/feature/native-swoole-http-client/tests/Integration/Http/Transport) as reference. Reuse `tests/Http/Fixtures/LoopbackHttpServer.php` for single-exchange cases. For keep-alive, delayed TLS, literal bytes and stalls use isolated loopback fixtures with assigned ports, bounded waits, exception-safe shutdown and worker-local temp files. Never depend on public services or wall-clock performance thresholds.

| Coverage | Required evidence |
| --- | --- |
| API and routing | Default/named selection, both fluent override directions, reconfiguration and handler identity, custom clients/handlers and async in both orders, standalone usage, all option layers, no hidden option leakage or silent substitution. Reflection guard for every installed RequestOptions constant plus unknown/internal keys. Real base_uri and multi-hop redirect through both modes. |
| Request and response | JSON, form, binary, empty POST vs bodyless GET after POST, HEAD, Expect threshold and explicit disable, Guzzle retry middleware and body rewinds, cookie jar across redirects and isolation across callers, repeated fields, Host casing and IPv6, 1.0 reply, custom reason, interim responses, outbound Upgrade refusal and unsolicited 101 with trailing bytes followed by a fresh connection, framing and encoding errors, SSE variants, invalid trailer metadata, PSR factories, actual wire values. No request on unsupported initial input. |
| TLS and routing policy | Trusted DNS and IP SAN, wrong peer and CA, explicit verification off, PEM mutual TLS, TLS 1.2 minimum negotiating 1.3 and explicit bounds, invalid pairs, proxy environment/bypass, policy and pin rejection before isolated dispatch. Preserve cURL streaming, proxy, policy, HTTP/2, asynchronous and explicit handler coverage. |
| Lifetime | Overlapping synchronous calls via `parallel()`, one active exchange per client, nested stats callbacks, capacity and eviction, zero retention, cross-origin redirects, TLS separation, same endpoint under different names, stale reconnect, large buffers, close outside coroutine, replacement and late returns, worker exit, fork and manual teardown. Verify no leaked handles, request references or timers. |
| Failures | DNS timeout vs lookup failure, refusal, reset during TLS vs receive, stalled TLS, warm reconnect with combined delays, shorter connect budget and longer successful response, stalled upload, drip body, finite and open SSE, zero timeouts, truncated length and chunked bodies including 4xx/5xx. Check precise exception, previous, events, attempt counts, cleanup and next borrower. Cancel during delay, connect, send, receive and SSE, including throwing cleanup and stats. |
| Consumers | Test real and fake requests, recording and stray policy, database release, retries, redirects, callbacks, Sentry, Telescope and OpenTelemetry on success/failure/cancellation, Inertia render/health/shutdown, timeout backoff and custom headers. Check actual SDK, Saloon and other HTTP callers for affected defaults and avoid duplicate instrumentation. |

Extend the observer tests with a truncated 200 and a timeout after 500 headers. Assert Sentry error span and breadcrumb, no Telescope response status or partial body, and unchanged rejection. Retain complete Guzzle HTTP-error coverage.

Extend `tests/Sentry/Features/HttpClientIntegrationTest.php` to compare the sent trace with the recorded child's `toTraceparent()` while the hub still holds the parent. Exercise no-span external propagation (no empty fields, preserve caller values). Clear the test's SDK external context callback in `finally`. Keep opt-out, recording-disabled and overlapping async coverage. Cover listed → unlisted → listed redirects with caller mapper, PSR and option headers, mixed-vendor baggage and one logical span. In a direct Guzzle stack place `Middleware::retry()` before `allow_redirects`. Follow listed → unlisted (503), retry from the original and verify both unlisted sends retain only caller fields. Extend OpenTelemetry's `PropagationCarriersTest` for a mixed-case baggage header, colliding key, untouched Sentry and vendor members and one resulting field.

Declare the HTTP handler's direct runtime requirements in `src/http/composer.json` and compare with root constraints in `tests/Http/PackageMetadataTest.php`. It uses `ext-swoole` (`^6.3.2-stable`) behavior and `ext-sockets` (`*`) errno constants. Both are already required by Engine.

Update `src/docs/http-client.md`, SSR in `src/docs/inertia.md`, distributed tracing in `src/docs/sentry.md`, OpenTelemetry baggage behavior, relevant lifecycle references and facade annotations. Document strict option limits, idle retention, timing, concurrency, lowercase names, reason phrases, trailer limitations and diagnostic differences. Follow current README and Laravel porting-guide criteria. Remove obsolete claims and dead paths found in the changed surface. Do not edit historical plans. Search the framework, tests, skeletons and private packages/apps for changed contracts, wrappers, stale references and competing option names.

Run checks sequentially from the components root with execution timeouts. Use PHPUnit for one file, `composer test:parallel -- --processes=4 --filter '...'` for related suites. Run the configured Engine server fixtures for service-dependent tests and confirm no unintended skips. Run `composer analyse` at coherent boundaries, `composer analyse:tests` for test rules and `composer lint:fix` before review/commit. Follow the current guide for Testbench, metadata, facade and documentation checks as affected. Review complete diffs and `git diff --check`. Leave broad matrices to CI.

## 7. Decide from production measurements

The success-path prototype saved 21–30% client CPU on warmed local SSR-shaped calls. At eight concurrent requests throughput improved about 41% with no delay and 15% with a 2 ms server wait. At 32 concurrent requests the native path used 32 vs 96 extra descriptors but peak PHP heap reached 10.3 vs 6.0 MiB. The prototype used a fixed origin, a bounded ObjectPool and no child deadline enforcement. It simulated rendering. These results justify investigation only.

After fresh owner confirmation that the machine is idle, follow [performance audits](../agents/performance-audits.md) and extend the [HTTP transport harness](../../tests/Benchmarks/HttpTransport/README.md). Compare unchanged baseline cURL, finished default cURL and explicit native through the same public stack. Keep dependencies and settings identical. Include real concurrent Inertia SSR on the named connection plus a separate controlled non-Swoole HTTP/HTTPS origin. Verify identical output and actual connection reuse. Measure cold and warm, serial and concurrent (8 and 32), small and large pages, immediate and delayed responses. Include above-cutoff reuse, mixed origins, failures and cleanup.

Use at least ten alternating fresh-process pairs per case. Report median and spread for throughput, p50/p95, client CPU, PHP heap, RSS, file descriptors, GC and new connections. Check the fork change separately on cURL with Sentry off and on. Isolate Waiter, timer and stats costs if they change the decision. Verify retained memory plateaus after large responses and descriptor counts recover. Record reproducible results beside the harness and remove the HTTP comparison item in `docs/todo.md` only once fulfilled. Require meaningful repeatable gains with correct behavior and no meaningful regression on existing paths. Rework and remeasure unexplained costs. Present unavoidable material tradeoffs to the owner before accepting them. No automatic default change.
