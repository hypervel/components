Foundation for Hypervel
===

[![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/hypervel/foundation)

## Differences From Laravel

Applications and packages use namespaced facade classes. The framework does not register global class aliases from application configuration or Composer package discovery. See [porting from Laravel](https://hypervel.org/docs/porting-from-laravel).

Hypervel's HTTP kernel contract includes the complete middleware stack, group,
alias, and priority management surface because framework and package providers
configure middleware through that contract. Custom HTTP kernels must implement
the same surface, and its mutators are intended for application boot.

Laravel's real-time facades are intentionally not supported. Define explicit facade classes or inject services from the container instead.

Deferred providers and their `services.php` manifest are omitted. Providers register once during worker startup; remove `DeferrableProvider` and `provides()` when porting them.

Maintenance responses are served by the running worker; Laravel's pre-bootstrap `maintenance.php` stub is not generated. Configure your reverse proxy or load balancer to serve a maintenance page when Hypervel is unavailable.

The application locale setters do not change the `app.locale` or `app.fallback_locale` configuration values. `App::setLocale()` applies only to the current request, while `App::setFallbackLocale()` is intended for application boot and changes the fallback shared by the worker.

Laravel's deprecated `VerifyCsrfToken` and `ValidateCsrfToken` middleware aliases and `Middleware::validateCsrfTokens()` method are intentionally not ported. Use `PreventRequestForgery` and configure request-forgery protection with `preventRequestForgery()`.

Laravel's deprecated HTTP kernel `$routeMiddleware` property and `getRouteMiddleware()` method are not ported; use `$middlewareAliases` and `getMiddlewareAliases()`. Likewise, Vite's deprecated `makeTag()`, `makeScriptTag()`, and `makeStylesheetTag()` extension points are not ported; override `makeScriptTagWithAttributes()` or `makeStylesheetTagWithAttributes()` instead.

Laravel Folio integration is omitted. `withRouting()` has no `pages` argument, and the middleware configuration has no `pages()` or `getPageMiddleware()` methods. Define page routes in the application's route files instead.

Laravel's `Application::handleRequest()` is omitted. Hypervel's HTTP server handles each request through the HTTP kernel, so applications have no `public/index.php` entry point.

The `php artisan serve` command starts Hypervel's configured Swoole servers directly instead of PHP's built-in development server.

`php artisan install:broadcasting` adds Echo configuration to the application file only for React apps. Other apps receive a standard `echo.js` file, imported from `resources/js/bootstrap.js` or `resources/js/app.js` when either exists. Vue apps, including those with only an `app.ts` file, can configure `@laravel/echo-vue` as described in the [broadcasting documentation](https://hypervel.org/docs/broadcasting#client-side-installation).

Environment detection honors startup `--env` arguments even when `runningInConsole()` is false, so server commands can select their environment while booting with HTTP semantics.

The default `dev` server process runs `php artisan watch` so the Watcher package can own and restart the long-running Swoole server. Official Hypervel skeletons and starter kits include `hypervel/watcher` as a development dependency.

Laravel's default Pail process is omitted because Hypervel has no Pail-equivalent command. Application logging remains controlled by the application's logging configuration.

Laravel's optional Whoops exception renderer is omitted. Hypervel's built-in renderer provides framework-aware query details and Blade source mapping while applications may still bind a custom `ExceptionRenderer` implementation.

Laravel's deprecated `HandleExceptions::forgetApp()` is omitted. Use `HandleExceptions::flushState()` for test cleanup.

Laravel Mix and the `mix()` helper are not ported; use Vite instead.

Laravel's `docs` command is not ported because it searches and opens the Laravel documentation. The Hypervel documentation is available at https://hypervel.org/docs.

`FailOnUnknownFields` accepts the contents of an `array` field without child rules. Define child rules or allowed array keys to restrict those contents.

Service providers register in four tiers: framework, discovered packages, [modules](https://hypervel.org/docs/modules) (ordered by module requirements), and application. `EventServiceProvider` discovers enabled modules' `Listeners` directories even when custom discovery paths are configured, and `EventServiceProvider::addEventDiscoveryPaths()` appends to the default `app/Listeners` path rather than replacing it.

`RouteCacheCommand` compiles routes in a fresh subprocess and passes the compiled route array to `protected function buildRouteCacheFile(array $compiled): string` instead of Laravel's `RouteCollection` parameter and `getFreshApplicationRoutes()` hook.

Laravel's `DatabaseMigrations` trait runs `migrate:rollback` during teardown. Hypervel [drops the tables on each database it refreshed](https://hypervel.org/docs/database-testing). Use disposable test databases and clean up external resources in the test.

Ported from: https://github.com/laravel/framework
