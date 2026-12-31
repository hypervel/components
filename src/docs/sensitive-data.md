# Sensitive Data

Use `#[Sensitive]` for a value on an object, `app.sensitive_fields` for a field or header name, and `Cache-Control: no-store` for a private HTTP response. These protections apply to diagnostic copies and form refill. Access control, storage encryption and the data you send to a client are separate decisions.

| Task | What to do |
| --- | --- |
| Keep a property out of structured logs and recorded events | [Mark the property](#properties) before passing the object to the logger. |
| Protect a request field, array key or serialized name | [Configure its name](#field-names) once at boot. |
| Keep a response body out of HTTP diagnostics | [Set the response header](#responses) before returning it. |
| Control which values return to a form | [Select old input](#old-input) on the redirect. |
| Limit what a recorder can retain | [Turn off unnecessary capture](#diagnostics). This also avoids reading and formatting those values. |

<a name="properties"></a>
## Mark properties with Sensitive

```php
use Hypervel\Support\Attributes\Sensitive;

final readonly class PaymentAttempt
{
    public function __construct(
        public string $orderNumber,
        #[Sensitive] public string $cardNumber,
    ) {
    }
}
```

Pass the object in structured context, for example `Log::info('Payment attempted', ['payment' => $attempt])`. Hypervel keeps the order number and replaces the card number with `REDACTED`. Do not interpolate the card number into the message.

A constructor parameter mark covers the stored property with the same name. If the names differ, mark the property directly. Use PHP's `#[SensitiveParameter]` to hide an argument in stack traces. Hypervel also honors that attribute on constructor parameters.

If you mark a stored property on a `Hypervel\Support\Collection` or `Hypervel\Support\Stringable` subclass, diagnostics show its public fields with sensitive values masked, or just its class name. Old input omits the object.

Keep objects intact until recording. A property attribute cannot protect earlier HTTP input, a renamed field in a JSON response or a value copied into an array. Configure those names separately. Use model visibility rules to control serialization and encryption to protect stored values.

<a name="field-names"></a>
## Configure field and header names

Add names to `config/app.php` before workers start. The list extends the built-in rules for every request and job.

```php
'sensitive_fields' => ['pin', 'card_number', 'X-Partner-Id'],
```

Configure whole names. A path or wildcard in the list fails at boot. Hypervel checks names at any depth, ignoring ASCII case, hyphens, underscores, dots and spaces. It also checks each part of a dotted name. Brackets separate distinct names.

| Input | Result with this list |
| --- | --- |
| `billing[pin]`, `billing.pin` or a nested `pin` | Protected |
| `billing_pin` | Visible. Add `billing_pin` if it also holds a secret. |
| `cardNumber`, `card_number`, `Card-Number`, `card.number` or `card number` | Protected |
| `card[number]` | Visible. Neither `card` nor `number` is on the list. |
| `shipping` | Visible |

Hypervel recognizes credential names and endings such as `password`, `password_confirmation`, `secret`, `token`, `api_key`, `code_verifier` and `recovery_code`. This includes `plainTextToken` and paging tokens. Names like `max_tokens`, `public_key` and `password_changed_at` remain visible.

Diagnostic fields also cover authorization, cookies, signatures and top-level HTTP input named `code`. Explicit marks and configured names mask even null and boolean values. Built-in name rules leave actual booleans and null readable in diagnostics.

Diagnostic URLs mask user information and sensitive query and fragment values. Hypervel filters each target in a `Link` header separately. Keep secrets out of path segments. If a parameter such as `next` carries a percent-encoded URL, add `next` to `app.sensitive_fields` to hide the entire value. Hypervel does not decode URLs inside parameter values.

<a name="responses"></a>
## Omit a response body

```php
return response()->json(['recovery' => $codes])
    ->header('Cache-Control', 'no-store');
```

Telescope, Inertia DevTools and Sentry skip the body when recording this response. The client still receives the data. Status, headers and other metadata can still be recorded. For JSON bodies you do want to record, configure the names that appear on the wire.

<a name="old-input"></a>
## Choose what returns to a form

Validation redirects, `withInput()` and `flashInput()` omit credentials and configured names instead of saving a placeholder. Uploaded files and arbitrary application objects are omitted too. A checkbox named `change_password` will lose its value even when the browser sends `1`. Use a name such as `change_password_requested` to keep that choice.

Ordinary fields named `code` or `signature` can refill a form. Use `one_time_password` or `recovery_code` for two-factor credentials. Hypervel excludes both automatically. For a custom credential name, add it to `app.sensitive_fields`. Typed text, including URLs, is preserved in allowed fields. See [flashing request input](/docs/{{version}}/requests#flashing-input-then-redirecting).

<a name="diagnostics"></a>
## Limit what gets recorded

Use structured fields for diagnostic data. Hypervel takes a detached snapshot before formatting. An opaque object can appear as its class name. A cycle, failed property read or traversal limit can produce `OMITTED`. The application keeps its original data.

- Keep credentials out of messages, exceptions, file paths and cache keys. A field filter cannot reliably find secrets in prose or inside an encoded string. For example, log a job ID instead of `$job->payload()`, which can contain a serialized command.
- Leave [Sentry collection](/docs/{{version}}/sentry#sensitive-data) and [OpenTelemetry](/docs/{{version}}/opentelemetry) HTTP capture off unless needed. Prefer a short allowlist. The SDK can filter additional fields. Review any data passed directly to an SDK.
- A database exception keeps SQL placeholders. Driver errors, raw SQL, query logs and explicitly inspected bindings can still include values. Disable Telescope's query watcher with `TELESCOPE_QUERY_WATCHER=false` when recording executed SQL would expose them.
- Mail previews, dumps, Redis keys, WebSocket messages and plain HTTP bodies can contain private data. Disable the relevant [Telescope watchers](/docs/{{version}}/telescope#available-watchers) or exclude those requests. Use `inertia.devtools.except` for private pages.
- [Activity Log](/docs/{{version}}/activity-log) excludes credential fields from automatic attribute selection. Review explicitly selected attributes, nested values and custom audit properties before storing them.
