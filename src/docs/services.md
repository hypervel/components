# Services

A service is an object that does work for many requests, such as a parser, a client or a manager. To use one, import its class and receive it as a parameter. The [service container](/docs/{{version}}/container) builds it and passes it in.

## Key rules

- Type-hint the concrete class named on the domain page. The services [listed below](#service-classes) have no static form, helper or string key.
- An ordinary class with no binding is built once and shared for the worker's lifetime. Never store a request, user, tenant or other per-call value on a service. Pass those values as method arguments. A binding or a lifetime attribute can give a class a [shorter lifetime](/docs/{{version}}/container#resolution-lifecycles).
- Take stable dependencies in the constructor. Use a method parameter in a controller action, a command or job `handle()` method, or a provider `boot()` method.
- An object you create with `new`, such as a validation rule, cannot be injected. Pass the service to its constructor from the code that creates it.
- Resolve from the container only in service providers, factories that assemble other services and test setup.
- Change a shared service's registrations only during boot. PHPStan reports boot-only calls made while handling a request.
- **Performance.** A constructor parameter is resolved once, when its consumer is built. Calls on it are plain method calls with no lookup. A method parameter is resolved from the container on every call.

## Choose where a service arrives

| Code | Receive the service |
| --- | --- |
| Controller, middleware, listener, command, another service | Constructor parameter |
| Controller action, command `handle()`, job `handle()`, provider `boot()` | Method parameter |
| Queued job | `handle()` method parameter. Store IDs and data on the job, never a service. |
| Validation rule or other object you construct | Constructor argument supplied by the caller |
| Application test | `$this->app->make(Service::class)` |

## Inject a service

```php
use Hypervel\DomainParser\DomainParser;

final readonly class TenantHostResolver
{
    public function __construct(private DomainParser $parser)
    {
    }

    public function subdomainOf(string $host): ?string
    {
        return $this->parser->subdomain($host);
    }
}
```

`TenantHostResolver` has no binding, so it is built once per worker. It holds only the parser. The host arrives with each call.

## Use method injection

Use a method parameter when the class is built before the service is needed, or when only one method needs it.

```php
use Hypervel\Console\Command;
use Hypervel\Doctor\Doctor;

final class VerifyReleaseCommand extends Command
{
    protected ?string $signature = 'release:verify';

    public function handle(Doctor $doctor): int
    {
        $report = $doctor->only('database', 'redis')->run();

        // An empty report means no check ran, so it cannot approve the release.
        return $report->diagnostics() === [] || $report->hasFailures() ? self::FAILURE : self::SUCCESS;
    }
}
```

This command runs on production servers, so its application lists `hypervel/doctor` under `require`. See [installing Doctor](/docs/{{version}}/doctor#installation).

## Pass a service to an object you construct

```php
use Hypervel\Http\Request;
use Hypervel\JmesPath\JmesPath;
use Hypervel\JmesPath\Rules\JmesPathExpression;

public function store(Request $request, JmesPath $jmespath): Response
{
    $request->validate([
        'filter' => ['required', new JmesPathExpression($jmespath)],
    ]);

    // ...
}
```

A rule that needs a service declares it as a required constructor parameter. Leaving it out is a PHP error at the call, not a lookup at validation time.

## Configure a service during boot

A shared service's registrations affect every request the worker handles, so make them once in a provider's `boot()` method.

```php
use Hypervel\JmesPath\JmesPath;
use Hypervel\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(JmesPath $jmespath): void
    {
        $jmespath->extend('lower', ['string'], static fn (string $value): string => mb_strtolower($value));
    }
}
```

A required parameter fails boot when its package is not installed. For a package the application installs only in development, such as Doctor, use a [nullable parameter](/docs/{{version}}/doctor-diagnostics#register-a-diagnostic).

## Select a named service

A manager owns several configured instances of one kind. Inject the manager and select by name where the work happens. Keep the selected instance in a local variable, not on a shared service.

```php
use Hypervel\Cache\CacheManager;

final readonly class ReportCache
{
    public function __construct(private CacheManager $caches)
    {
    }

    public function forget(string $reportId): void
    {
        $this->caches->store('reports')->forget("report:{$reportId}");
    }
}
```

## Use a service in a test

An application test gets the same object production code receives. Every test starts with a fresh application, so registrations made in one test do not reach the next.

```php
use Hypervel\JmesPath\JmesPath;

public function testSelectsDelayedShipments(): void
{
    $jmespath = $this->app->make(JmesPath::class);

    $this->assertSame(['T1'], $jmespath->search(
        "shipments[?status == 'delayed'].id",
        ['shipments' => [['id' => 'T1', 'status' => 'delayed'], ['id' => 'T2', 'status' => 'sent']]],
        associative: true,
    ));
}
```

In a unit test, construct the class under test directly and pass it the real service or a typed double.

## Fix a removed static call

PHPStan reports a removed class with `hypervel.removedClass` and names the class to inject. The report is on the `use` line, once for the file. A call, `new` or `::class` that writes a qualified name, such as `Facades\JmesPath::search()`, is reported where it is written.

```text
Hypervel\JmesPath\Facades\JmesPath was removed. Inject Hypervel\JmesPath\JmesPath.
```

Add the parameter where the code receives its dependencies and call the same method on it.

<a name="service-classes"></a>
## Service classes

| Domain | Inject |
| --- | --- |
| [Doctor](/docs/{{version}}/doctor) | `Hypervel\Doctor\Doctor` |
| [Domain Parser](/docs/{{version}}/domain-parser) | `Hypervel\DomainParser\DomainParser` |
| [JMESPath](/docs/{{version}}/jmespath) | `Hypervel\JmesPath\JmesPath` |
