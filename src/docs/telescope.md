# Hypervel Telescope

- [Introduction](#introduction)
- [Installation](#installation)
    - [Local Only Installation](#local-only-installation)
    - [Configuration](#configuration)
    - [Data Pruning](#data-pruning)
    - [Dashboard Authorization](#dashboard-authorization)
- [Upgrading Telescope](#upgrading-telescope)
- [Managing Telescope](#managing-telescope)
    - [Viewing Entries From the Command Line](#viewing-entries-from-the-command-line)
    - [Controlling Recording](#controlling-recording)
    - [Deferred Storage](#deferred-storage)
- [Filtering](#filtering)
    - [Entries](#filtering-entries)
    - [Batches](#filtering-batches)
- [Tagging](#tagging)
- [Available Watchers](#available-watchers)
    - [Batch Watcher](#batch-watcher)
    - [Cache Watcher](#cache-watcher)
    - [Command Watcher](#command-watcher)
    - [Dump Watcher](#dump-watcher)
    - [Event Watcher](#event-watcher)
    - [Exception Watcher](#exception-watcher)
    - [Gate Watcher](#gate-watcher)
    - [HTTP Client Watcher](#http-client-watcher)
    - [Job Watcher](#job-watcher)
    - [Log Watcher](#log-watcher)
    - [Mail Watcher](#mail-watcher)
    - [Model Watcher](#model-watcher)
    - [Notification Watcher](#notification-watcher)
    - [Query Watcher](#query-watcher)
    - [Redis Watcher](#redis-watcher)
    - [Reverb Watcher](#reverb-watcher)
    - [Request Watcher](#request-watcher)
    - [Schedule Watcher](#schedule-watcher)
    - [View Watcher](#view-watcher)
- [Displaying User Avatars](#displaying-user-avatars)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

[Hypervel Telescope](https://github.com/hypervel/telescope) makes a wonderful companion to your local Hypervel development environment. Telescope provides insight into the requests coming into your application, exceptions, log entries, database queries, queued jobs, mail, notifications, cache operations, scheduled tasks, variable dumps, and more.

<a name="installation"></a>
## Installation

You may use the Composer package manager to install Telescope into your Hypervel project:

```shell
composer require hypervel/telescope
```

After installing Telescope, publish its configuration, migrations, and service provider using the `telescope:install` Artisan command. After installing Telescope, you should also run the `migrate` command in order to create the tables needed to store Telescope's data:

```shell
php artisan telescope:install

php artisan migrate
```

Finally, you may access the Telescope dashboard via the `/telescope` route.

<a name="local-only-installation"></a>
### Local Only Installation

If you plan to only use Telescope to assist your local development, you may install Telescope using the `--dev` flag:

```shell
composer require hypervel/telescope --dev

php artisan telescope:install

php artisan migrate
```

After running `telescope:install`, you should remove the `TelescopeServiceProvider` service provider registration from your application's `bootstrap/providers.php` configuration file. Instead, manually register Telescope's service providers in the `register` method of your `App\Providers\AppServiceProvider` class. We will ensure the current environment is `local` before registering the providers:

```php
/**
 * Register any application services.
 */
public function register(): void
{
    if ($this->app->environment('local') && class_exists(\Hypervel\Telescope\TelescopeServiceProvider::class)) {
        $this->app->register(\Hypervel\Telescope\TelescopeServiceProvider::class);
        $this->app->register(TelescopeServiceProvider::class);
    }
}
```

Finally, you should also prevent the Telescope package from being [auto-discovered](/docs/{{version}}/packages#package-discovery) by adding the following to your `composer.json` file:

```json
"extra": {
    "hypervel": {
        "dont-discover": [
            "hypervel/telescope"
        ]
    }
},
```

<a name="configuration"></a>
### Configuration

After publishing Telescope's configuration, its primary configuration file will be located at `config/telescope.php`. This configuration file allows you to configure your [watcher options](#available-watchers). Each configuration option includes a description of its purpose, so be sure to thoroughly explore this file.

If desired, you may disable Telescope's data collection entirely using the `enabled` configuration option:

```php
'enabled' => (bool) env('TELESCOPE_ENABLED', true),
```

<a name="content-security-policy-csp-nonce"></a>
#### Content Security Policy (CSP) Nonce

If you would like to use a [nonce attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Global_attributes/nonce) on the script and style tags used in Telescope views as part of your [Content Security Policy](https://developer.mozilla.org/en-US/docs/Web/HTTP/CSP), you may use the `Telescope::cspNonce` method to specify the nonce to use. Because the nonce is scoped to the current request, invoke this method within middleware so that a new nonce is assigned for each request:

```php
use Closure;
use Hypervel\Http\Request;
use Hypervel\Support\Str;
use Hypervel\Telescope\Telescope;
use Symfony\Component\HttpFoundation\Response;

public function handle(Request $request, Closure $next): Response
{
    $nonce = Str::random(40);

    Telescope::cspNonce($nonce);

    return $next($request)->withHeaders([
        'Content-Security-Policy' => "script-src 'nonce-{$nonce}'; style-src 'nonce-{$nonce}'",
    ]);
}
```

You may add this middleware to the `middleware` option in your application's `config/telescope.php` configuration file:

```php
'middleware' => [
    'web',
    App\Http\Middleware\AddTelescopeCspNonce::class,
    Authorize::class,
],
```

<a name="data-pruning"></a>
### Data Pruning

When Telescope is enabled and its storage driver provides a `PrunableRepository`, it schedules `telescope:prune` daily at 01:13 and keeps the last 24 hours of entries. In `config/telescope.php`, use `pruning.hours` to change retention and `pruning.keep_exceptions` to retain exceptions. Change `pruning.schedule` to choose another time, or set `pruning.enabled` to `false` to turn off automatic pruning.

> [!WARNING]
> Without regular cleanup, the Telescope entries table can grow quickly.

You may also run the command manually:

```shell
php artisan telescope:prune --hours=48 --keep-exceptions
```

<a name="dashboard-authorization"></a>
### Dashboard Authorization

The Telescope dashboard may be accessed via the `/telescope` route. By default, you will only be able to access this dashboard in the `local` environment. Within your `app/Providers/TelescopeServiceProvider.php` file, there is an [authorization gate](/docs/{{version}}/authorization#gates) definition. This authorization gate controls access to Telescope in **non-local** environments. You are free to modify this gate as needed to restrict access to your Telescope installation:

```php
use App\Models\User;

/**
 * Register the Telescope gate.
 *
 * This gate determines who can access Telescope in non-local environments.
 */
protected function gate(): void
{
    Gate::define('viewTelescope', function (User $user) {
        return in_array($user->email, [
            'john@example.com',
        ]);
    });
}
```

Since the dashboard doesn't require a login in the `local` environment, Telescope rejects local dashboard requests that a [trusted proxy](/docs/{{version}}/requests#configuring-trusted-proxies) forwards on behalf of a public IP address, such as visitors arriving through an ngrok or Expose tunnel. Until you configure trusted proxies, requests to ngrok and Expose hostnames fail with an error, since Telescope can't see the visitor's address. To share the dashboard through a tunnel, run the application in a non-local environment so the gate protects it.

> [!WARNING]
> You should ensure you change your `APP_ENV` environment variable to `production` in your production environment. Otherwise, your Telescope installation will be publicly available.

<a name="upgrading-telescope"></a>
## Upgrading Telescope

When upgrading to a new major version of Telescope, it's important that you carefully review [the release notes](https://github.com/hypervel/telescope/releases).

In addition, when upgrading to any new Telescope version, you may re-publish Telescope's configuration file to review any newly added options:

```shell
php artisan telescope:publish --force
```

<a name="managing-telescope"></a>
## Managing Telescope

You may pause Telescope recording without disabling the package entirely using the `telescope:pause` command:

```shell
php artisan telescope:pause
```

To resume recording, use the `telescope:resume` command:

```shell
php artisan telescope:resume
```

You may delete all Telescope entries and monitored tags using the `telescope:clear` command:

```shell
php artisan telescope:clear
```

<a name="viewing-entries-from-the-command-line"></a>
### Viewing Entries From the Command Line

In addition to the dashboard, you may inspect recorded entries using the `telescope:list` and `telescope:show` Artisan commands. The `telescope:list` command lists the most recent entries, optionally filtered by entry type, tag, batch ID, or family hash:

```shell
php artisan telescope:list request
php artisan telescope:list exception --limit=5
php artisan telescope:list request --tag=Auth:42
```

When more entries are available, the command displays a `--before` value you may pass to view the next page.

The `telescope:show` command displays an entry along with the other entries recorded in the same batch, such as the queries, cache operations, and logs recorded while handling a request. You may pass a full entry UUID, the shortened UUID displayed by `telescope:list`, `latest`, or `latest:{type}`. The `--type` option limits the related entries to the given types:

```shell
php artisan telescope:show latest:request
php artisan telescope:show 79a09461 --type=query,cache
```

Long SQL queries, messages, and payloads are truncated unless you provide the `--full` option. Both commands also accept a `--json` option if you would like to process their output with other tools.

<a name="controlling-recording"></a>
### Controlling Recording

You may use the `shouldListenUsing` method to decide whether Telescope should begin recording a request, command, scheduled task, or queued job. Register the callback in your `TelescopeServiceProvider`; it is evaluated before each recording opportunity:

```php
use Hypervel\Telescope\Telescope;

public function register(): void
{
    Telescope::shouldListenUsing(
        fn (): bool => ! $this->app->isDownForMaintenance(),
    );
}
```

This callback controls whether recording begins. For tenant-aware commands (as with HTTP requests), it runs before tenant selection; use `Telescope::filter()` to keep individual entries by tenant tag. To choose which collected entries are stored, use Telescope's [entry and batch filters](#filtering).

Ordinary child coroutines inherit the parent's recording state and batch. [Detached background coroutines](/docs/{{version}}/coroutines#detached-background-work) start with recording disabled and no parent batch, unless those values were explicitly copied into the child. Recording can then begin through the usual request, command, job, or scheduled-task lifecycle.

<a name="deferred-storage"></a>
### Deferred Storage

By default, Telescope defers storage until the current coroutine finishes. This keeps storage work out of the request, command, or job handler, but it does not move that work to a background process. You may disable this behavior using the `defer` option in your `config/telescope.php` file.

In a `Telescope::afterStoring` callback, read each entry's `content` as an array. Custom repositories should encode the value only in the row they write.

<a name="filtering"></a>
## Filtering

<a name="filtering-entries"></a>
### Entries

You may filter the data that is recorded by Telescope via the `filter` closure that is defined in your `App\Providers\TelescopeServiceProvider` class. By default, this closure records all data in the `local` environment and exceptions, failed jobs, scheduled tasks, and data with monitored tags in all other environments:

```php
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

/**
 * Register any application services.
 */
public function register(): void
{
    Telescope::filter(function (IncomingEntry $entry) {
        if ($this->app->environment('local')) {
            return true;
        }

        return $entry->isReportableException() ||
            $entry->isFailedJob() ||
            $entry->isScheduledTask() ||
            $entry->isSlowQuery() ||
            $entry->hasMonitoredTag();
    });
}
```

<a name="filtering-batches"></a>
### Batches

While the `filter` closure filters data for individual entries, you may use the `filterBatch` method to register a closure that filters all data for a given request or console command. If the closure returns `true`, all of the entries are recorded by Telescope:

```php
use Hypervel\Support\Collection;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

/**
 * Register any application services.
 */
public function register(): void
{
    Telescope::filterBatch(function (Collection $entries) {
        if ($this->app->environment('local')) {
            return true;
        }

        return $entries->contains(function (IncomingEntry $entry) {
            return $entry->isReportableException() ||
                $entry->isFailedJob() ||
                $entry->isScheduledTask() ||
                $entry->isSlowQuery() ||
                $entry->hasMonitoredTag();
            });
    });
}
```

<a name="tagging"></a>
## Tagging

Telescope allows you to search entries by "tag". Often, tags are Eloquent model class names or authenticated user IDs which Telescope automatically adds to entries. Occasionally, you may want to attach your own custom tags to entries. To accomplish this, you may use the `Telescope::tag` method. The `tag` method accepts a closure which should return an array of tags. The tags returned by the closure will be merged with any tags Telescope would automatically attach to the entry. Typically, you should call the `tag` method within the `register` method of your `App\Providers\TelescopeServiceProvider` class:

```php
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

/**
 * Register any application services.
 */
public function register(): void
{
    Telescope::tag(function (IncomingEntry $entry) {
        return $entry->type === EntryType::REQUEST
            ? ['status:'.$entry->content['response_status']]
            : [];
    });
}
```

In the dashboard, clicking a tag shows entries with that exact tag. To find entries with any of several tags, enter a comma-separated list in the search field.

When Telescope inspects an object for model tags or records the properties of a job or event, it skips static properties and properties with a PHP `get` hook. This avoids running application code or exposing a value the hook hides.

When `hypervel/tenancy` is enabled, Telescope tags tenant entries with `tenant:{uuid}` (controlled by `TELESCOPE_TENANCY_TAG_ENTRIES`) and classifies its database monitoring tables as global on the tenant database; see [Tenancy Telescope](/docs/{{version}}/tenancy#telescope).

<a name="available-watchers"></a>
## Available Watchers

Telescope "watchers" gather application data when a request or console command is executed. You may customize the list of watchers that you would like to enable within your `config/telescope.php` configuration file:

```php
'watchers' => [
    Watchers\CacheWatcher::class => true,
    Watchers\CommandWatcher::class => true,
    // ...
],
```

Some watchers also allow you to provide additional customization options:

```php
'watchers' => [
    Watchers\QueryWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_QUERY_WATCHER', true),
        'slow' => 100,
    ],
    // ...
],
```

<a name="batch-watcher"></a>
### Batch Watcher

The batch watcher records information about queued [batches](/docs/{{version}}/queues#job-batching), including the job and connection information.

<a name="cache-watcher"></a>
### Cache Watcher

The cache watcher records data when a cache key is hit, missed, updated and forgotten.

<a name="command-watcher"></a>
### Command Watcher

The command watcher records the command name, exit code, and input structure whenever an Artisan command is executed. Positional argument values and options that accept values are redacted, including their configured defaults. Value-less flag and negatable option state remains visible. If you would like to exclude certain commands from being recorded by the watcher, you may specify the command in the `ignore` option within your `config/telescope.php` file:

```php
'watchers' => [
    Watchers\CommandWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_COMMAND_WATCHER', true),
        'ignore' => ['key:generate'],
    ],
    // ...
],
```

<a name="dump-watcher"></a>
### Dump Watcher

The dump watcher records and displays your variable dumps in Telescope. When using Hypervel, variables may be dumped using the global `dump` function. The dump watcher tab must be open in a browser for the dump to be recorded, otherwise, the dumps will be ignored by the watcher.

<a name="event-watcher"></a>
### Event Watcher

The event watcher records the payload, listeners, and broadcast data for any [events](/docs/{{version}}/events) dispatched by your application. The Hypervel framework's internal events are ignored by the Event watcher.

<a name="exception-watcher"></a>
### Exception Watcher

The exception watcher records the data and stack trace for any reportable exceptions that are thrown by your application.

<a name="gate-watcher"></a>
### Gate Watcher

The gate watcher records the data and result of [gate and policy](/docs/{{version}}/authorization) checks by your application. If you would like to exclude certain abilities from being recorded by the watcher, you may specify those in the `ignore_abilities` option in your `config/telescope.php` file:

```php
'watchers' => [
    Watchers\GateWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_GATE_WATCHER', true),
        'ignore_abilities' => ['viewNova'],
    ],
    // ...
],
```

<a name="http-client-watcher"></a>
### HTTP Client Watcher

The HTTP client watcher records outgoing [HTTP client requests](/docs/{{version}}/http-client) made by your application, including requests from third-party SDKs that use Guzzle.

Each entry is tagged with the destination host. You can also filter by the framework feature that sent the request:

| Tag | Outgoing requests |
| --- | --- |
| `ai` | AI provider calls and remote file downloads by the AI SDK |
| `api-client` | Requests made through Hypervel's API Client |
| `broadcasting` | Pusher and Reverb broadcast API calls |
| `image` | Remote images fetched by `Image::fromUrl()` |
| `inertia-ssr` | Inertia server-side rendering, health checks, and shutdown |
| `mcp` | MCP client HTTP requests, including OAuth discovery and authorization server requests |
| `passport` | Remote OAuth documents fetched by Passport |
| `reverb-webhook` | Webhooks delivered by Reverb |
| `saloon` | Requests sent by Saloon connectors |
| `schedule-ping` | HTTP pings before or after scheduled tasks |
| `scout` | Scout search service requests, also tagged with `meilisearch` or `typesense` |
| `slack-notification` | Slack notifications sent through the Slack API or an incoming webhook |
| `socialite` | Socialite provider requests, including token exchanges and user profiles |

When you supply your own Guzzle client for Socialite, Slack webhooks, or scheduler pings, its configured tags apply in place of the automatic source tag.

You may exclude individual outgoing requests from being recorded or attach custom Telescope tags using the HTTP client's [Telescope recording methods](/docs/{{version}}/http-client#telescope-recording).

For a Guzzle client used directly, set the `telescope_enabled` option to `false` on the client or an individual request to disable recording:

```php
$client = new \GuzzleHttp\Client(['telescope_enabled' => false]);
```

Telescope masks credential headers, cookies, CSRF headers, OAuth and AWS credentials, one-time tokens and URL signatures by default, even locally. The same field rules apply to structured input and output, sessions, view data, Context, model changes, logs, exceptions, jobs, events, gate arguments, cache values and notification responses. Telescope masks `code` in URL queries and fragment parameters, top-level HTTP input and recorded old input. It omits response bodies from incoming requests with `Cache-Control: no-store`. Only the recorded copies change.

Register additional names in `TelescopeServiceProvider::boot()`. Header names are case-insensitive. A field name such as `service_token` matches at any depth in an array. A dotted path such as `credentials.pin` matches that literal key at the root and the nested field, including `credentials[pin]` in a query or multipart form. For gate checks and named events, paths start at each positional argument. A hidden field covers all its children. Keep secrets out of free text and URL paths. Disable the Query, Redis and Reverb watchers if statements, commands or messages can include secrets. Mail previews and downloads contain the full message. Disable the Mail watcher for sensitive mail and exclude outgoing requests whose credentials appear in unstructured bodies.

```php
Telescope::hideHeaders(['x-service-secret']);
Telescope::hideFields(['credentials.pin', 'service_token']);
```

You may ignore specific hosts or limit the recorded request and response payload sizes using the watcher's configuration options:

```php
'watchers' => [
    Watchers\ClientRequestWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_CLIENT_REQUEST_WATCHER', true),
        'ignore_hosts' => [],
        'request_size_limit' => (int) env('TELESCOPE_HTTP_CLIENT_REQUEST_SIZE_LIMIT', 64),
        'response_size_limit' => (int) env('TELESCOPE_HTTP_CLIENT_RESPONSE_SIZE_LIMIT', 64),
        'truncate_oversized' => (bool) env('TELESCOPE_HTTP_CLIENT_TRUNCATE_OVERSIZED', false),
    ],

    // ...
],
```

By default, Telescope skips known oversized bodies before reading them and records `Purged By Telescope`. With `truncate_oversized` enabled, Telescope reads the full body to mask structured fields before truncating. Raw multipart bodies are always omitted. Use the Hypervel HTTP client for structured multipart entries.

<a name="job-watcher"></a>
### Job Watcher

The job watcher records the data and status of any [jobs](/docs/{{version}}/queues) dispatched by your application. When the [Context](/docs/{{version}}/context) facade contains data, Telescope stores that context with the job entry so queued work can be traced back to the request or command that dispatched it.

<a name="log-watcher"></a>
### Log Watcher

The log watcher records the [log data](/docs/{{version}}/logging) for any logs written by your application. Context shared through Hypervel's [Context](/docs/{{version}}/context) facade is displayed with the log entry metadata.

By default, Telescope will only record logs at the `error` level and above. However, you can modify the `level` option in your application's `config/telescope.php` configuration file to modify this behavior:

```php
'watchers' => [
    Watchers\LogWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_LOG_WATCHER', true),
        'level' => 'debug',
    ],

    // ...
],
```

<a name="mail-watcher"></a>
### Mail Watcher

The mail watcher stores complete [emails](/docs/{{version}}/mail) for browser previews and `.eml` downloads. Anyone with access can read one-time links such as password resets. Disable `MailWatcher` where Telescope users must not see those messages.

<a name="model-watcher"></a>
### Model Watcher

The model watcher records model changes whenever an Eloquent [model event](/docs/{{version}}/eloquent#events) is dispatched. You may specify which model events should be recorded via the watcher's `events` option:

```php
'watchers' => [
    Watchers\ModelWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_MODEL_WATCHER', true),
        'events' => ['eloquent.created*', 'eloquent.updated*'],
    ],
    // ...
],
```

If you would like to record the number of models hydrated during a given request, enable the `hydrations` option:

```php
'watchers' => [
    Watchers\ModelWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_MODEL_WATCHER', true),
        'hydrations' => true,
    ],
    // ...
],
```

<a name="notification-watcher"></a>
### Notification Watcher

The notification watcher records all [notifications](/docs/{{version}}/notifications) sent by your application. If the notification triggers an email and you have the mail watcher enabled, the email will also be available for preview on the mail watcher screen.

<a name="query-watcher"></a>
### Query Watcher

The query watcher records the raw SQL, bindings, and execution time for all queries that are executed by your application. The watcher also tags any queries slower than 100 milliseconds as `slow`. You may customize the slow query threshold using the watcher's `slow` option:

```php
'watchers' => [
    Watchers\QueryWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_QUERY_WATCHER', true),
        'slow' => 50,
    ],
    // ...
],
```

<a name="redis-watcher"></a>
### Redis Watcher

The Redis watcher records all [Redis](/docs/{{version}}/redis) commands executed by your application. If you are using Redis for caching, cache commands will also be recorded by the Redis watcher.

<a name="reverb-watcher"></a>
### Reverb Watcher

The Reverb watcher records [Reverb](/docs/{{version}}/reverb) WebSocket events such as established and closed connections, created and removed channels, and pruned connections:

```php
'watchers' => [
    Watchers\ReverbWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_REVERB_WATCHER', true),
        'events' => [
            'connection_established',
            'connection_closed',
            'channel_created',
            'channel_removed',
            'connection_pruned',
        ],
        'message_size_limit' => (int) env('TELESCOPE_REVERB_MESSAGE_SIZE_LIMIT', 64),
    ],

    // ...
],
```

You may also add `message_received` or `message_sent` to the `events` array to record WebSocket message payloads. These events can create a large number of Telescope entries, so they should only be enabled for targeted debugging.

The `message_size_limit` option is measured in kilobytes and limits the payload recorded for each message event. Lower this value when observing high-volume message traffic to reduce Telescope's storage usage.

<a name="request-watcher"></a>
### Request Watcher

The request watcher records the request, headers, session, and response data associated with any requests handled by the application. Hypervel also records the current [Context](/docs/{{version}}/context) data and low-level [coroutine context](/docs/{{version}}/coroutine-context) for the request, which are shown on the request detail view. The coroutine context holds credentials such as the session ID, so Telescope records a description of each string, array, and object, such as `string(40)`, instead of the value. The `Worker memory peak` value is the highest memory usage observed by the worker process, not memory used only by that request. The `size_limit` option limits plain-text request bodies and recorded response bodies in kilobytes.

```php
'watchers' => [
    Watchers\RequestWatcher::class => [
        'enabled' => (bool) env('TELESCOPE_REQUEST_WATCHER', true),
        'size_limit' => (int) env('TELESCOPE_RESPONSE_SIZE_LIMIT', 64),
        'ignore_http_methods' => [],
        'ignore_status_codes' => [],
    ],
    // ...
],
```

You may also use the `ignore_http_methods` and `ignore_status_codes` options to skip recording requests by HTTP method or response status code.

The [credential masking settings](#http-client-watcher) also apply to incoming request entries, including signed URLs in redirects, referrer headers and the session's previous or intended URL.

<a name="schedule-watcher"></a>
### Schedule Watcher

The schedule watcher records the task type, description, expression, timezone, output, status, and exit code of any [scheduled tasks](/docs/{{version}}/scheduling) run by your application. Opaque command lines are not stored. Describe or name a scheduled command to identify it in Telescope; otherwise, Telescope displays `Scheduled command`.

<a name="view-watcher"></a>
### View Watcher

The view watcher records the [view](/docs/{{version}}/views) name, path, data, and "composers" used when rendering views.

<a name="displaying-user-avatars"></a>
## Displaying User Avatars

The Telescope dashboard displays the user avatar for the user that was authenticated when a given entry was saved. By default, Telescope will retrieve avatars using the Gravatar web service. However, you may customize the avatar URL by registering a callback in your `App\Providers\TelescopeServiceProvider` class. The callback will receive the user's ID and email address and should return the user's avatar image URL:

```php
use App\Models\User;
use Hypervel\Telescope\Telescope;

/**
 * Register any application services.
 */
public function register(): void
{
    // ...

    Telescope::avatar(function (?string $id, ?string $email) {
        return ! is_null($id)
            ? '/avatars/'.User::find($id)->avatar_path
            : '/generic-avatar.jpg';
    });
}
```

<a name="credits"></a>
## Credits

Hypervel Telescope began as a port of [Laravel Telescope](https://github.com/laravel/telescope) and has been adapted for Hypervel's framework architecture and coroutine runtime.
