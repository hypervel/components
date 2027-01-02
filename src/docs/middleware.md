# Middleware

- [Introduction](#introduction)
- [Defining Middleware](#defining-middleware)
- [Registering Middleware](#registering-middleware)
    - [Global Middleware](#global-middleware)
    - [Assigning Middleware to Routes](#assigning-middleware-to-routes)
    - [Middleware Groups](#middleware-groups)
    - [Middleware Aliases](#middleware-aliases)
    - [Sorting Middleware](#sorting-middleware)
- [Middleware Parameters](#middleware-parameters)
- [Terminable Middleware](#terminable-middleware)

<a name="introduction"></a>
## Introduction

Middleware provide a convenient mechanism for inspecting and filtering HTTP requests entering your application. For example, Hypervel includes a middleware that verifies the user of your application is authenticated. If the user is not authenticated, the middleware will redirect the user to your application's login screen. However, if the user is authenticated, the middleware will allow the request to proceed further into the application.

Additional middleware can be written to perform a variety of tasks besides authentication. For example, a logging middleware might log all incoming requests to your application. A variety of middleware are included in Hypervel, including middleware for authentication and CSRF protection; however, all user-defined middleware are typically located in your application's `app/Http/Middleware` directory.

<a name="defining-middleware"></a>
## Defining Middleware

To create a new middleware, use the `make:middleware` Artisan command:

```shell
php artisan make:middleware EnsureTokenIsValid
```

This command will place a new `EnsureTokenIsValid` class within your `app/Http/Middleware` directory. In this middleware, we will only allow access to the route if the supplied `token` input matches a specified value. Otherwise, we will redirect the users back to the `/home` URI:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTokenIsValid
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Hypervel\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->input('token') !== 'my-secret-token') {
            return redirect('/home');
        }

        return $next($request);
    }
}
```

As you can see, if the given `token` does not match our secret token, the middleware will return an HTTP redirect to the client; otherwise, the request will be passed further into the application. To pass the request deeper into the application (allowing the middleware to "pass"), you should call the `$next` callback with the `$request`.

It's best to envision middleware as a series of "layers" HTTP requests must pass through before they hit your application. Each layer can examine the request and even reject it entirely.

> [!NOTE]
> All middleware are resolved via the [service container](/docs/{{version}}/container), so you may type-hint any dependencies you need within a middleware's constructor.

<a name="middleware-and-responses"></a>
#### Middleware and Responses

Of course, a middleware can perform tasks before or after passing the request deeper into the application. For example, the following middleware would perform some task **before** the request is handled by the application:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BeforeMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        // Perform action

        return $next($request);
    }
}
```

However, this middleware would perform its task **after** the request is handled by the application:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AfterMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Perform action

        return $response;
    }
}
```

<a name="registering-middleware"></a>
## Registering Middleware

<a name="global-middleware"></a>
### Global Middleware

If you want a middleware to run during every HTTP request to your application, you may append it to the global middleware stack in your application's `bootstrap/app.php` file:

```php
use App\Http\Middleware\EnsureTokenIsValid;
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->append(EnsureTokenIsValid::class);
})
```

`withMiddleware()` runs its callback while building the application, before Hypervel loads `.env` and configuration. If you need configuration values, read them in a callback that runs later, such as the one accepted by `trustHosts()`, or configure the middleware in a service provider's `boot()` method.

Use `append()` to add middleware at the end of the global stack or `prepend()` to add it at the beginning.

If a middleware needs to run at a specific point in Hypervel's default global middleware stack, you may use the `insertBefore` and `insertAfter` methods. Both methods accept the middleware already in the stack that you want to position against, followed by the middleware you want to insert:

```php
use App\Http\Middleware\SanitizeInput;
use App\Http\Middleware\StripCrossOriginReferer;
use Hypervel\Foundation\Http\Middleware\TrimStrings;
use Hypervel\Http\Middleware\TrustProxies;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->insertAfter(TrustProxies::class, StripCrossOriginReferer::class);

    $middleware->insertBefore(TrimStrings::class, SanitizeInput::class);
})
```

You may also pass an array of middleware as the second argument to either method.

> [!WARNING]
> If the middleware you are positioning against is not part of the default global middleware stack, or the stack you pass to the `use` method, nothing will be inserted.

<a name="preferring-json-responses"></a>
#### Preferring JSON Responses

For API-first applications, you may configure Hypervel to prefer JSON responses when a request does not include a specific `Accept` header:

```php
use Hypervel\Foundation\Application;

$app = Application::configure(basePath: dirname(__DIR__))
    ->prefersJsonResponses()
    ->create();
```

Requests with a specific media type in their `Accept` header are left unchanged.

<a name="manually-managing-hypervels-default-global-middleware"></a>
#### Manually Managing Hypervel's Default Global Middleware

If you would like to manage Hypervel's global middleware stack manually, you may provide Hypervel's default stack of global middleware to the `use` method. Then, you may adjust the default middleware stack as necessary:

```php
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->use([
        \Hypervel\Http\Middleware\ValidatePathEncoding::class,
        \Hypervel\Foundation\Http\Middleware\InvokeDeferredCallbacks::class,
        // \Hypervel\Http\Middleware\TrustHosts::class,
        \Hypervel\Http\Middleware\TrustProxies::class,
        \Hypervel\Http\Middleware\HandleCors::class,
        \Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Hypervel\Http\Middleware\ValidatePostSize::class,
        \Hypervel\Foundation\Http\Middleware\TrimStrings::class,
        \Hypervel\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ]);
})
```

<a name="assigning-middleware-to-routes"></a>
### Assigning Middleware to Routes

If you would like to assign middleware to specific routes, you may invoke the `middleware` method when defining the route:

```php
use App\Http\Middleware\EnsureTokenIsValid;

Route::get('/profile', function () {
    // ...
})->middleware(EnsureTokenIsValid::class);
```

You may assign multiple middleware to the route by passing an array of middleware names to the `middleware` method:

```php
Route::get('/', function () {
    // ...
})->middleware([First::class, Second::class]);
```

<a name="excluding-middleware"></a>
#### Excluding Middleware

When assigning middleware to a group of routes, you may occasionally need to prevent the middleware from being applied to an individual route within the group. You may accomplish this using the `withoutMiddleware` method:

```php
use App\Http\Middleware\EnsureTokenIsValid;

Route::middleware([EnsureTokenIsValid::class])->group(function () {
    Route::get('/', function () {
        // ...
    });

    Route::get('/profile', function () {
        // ...
    })->withoutMiddleware([EnsureTokenIsValid::class]);
});
```

You may also exclude a given set of middleware from an entire [group](/docs/{{version}}/routing#route-groups) of route definitions:

```php
use App\Http\Middleware\EnsureTokenIsValid;

Route::withoutMiddleware([EnsureTokenIsValid::class])->group(function () {
    Route::get('/profile', function () {
        // ...
    });
});
```

The `withoutMiddleware` method can only remove route middleware and does not apply to [global middleware](#global-middleware).

<a name="middleware-groups"></a>
### Middleware Groups

Sometimes you may want to group several middleware under a single key to make them easier to assign to routes. You may accomplish this using the `appendToGroup` method within your application's `bootstrap/app.php` file:

```php
use App\Http\Middleware\First;
use App\Http\Middleware\Second;
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->appendToGroup('group-name', [
        First::class,
        Second::class,
    ]);

    $middleware->prependToGroup('group-name', [
        First::class,
        Second::class,
    ]);
})
```

Middleware groups may be assigned to routes and controller actions using the same syntax as individual middleware:

```php
Route::get('/', function () {
    // ...
})->middleware('group-name');

Route::middleware(['group-name'])->group(function () {
    // ...
});
```

<a name="hypervels-default-middleware-groups"></a>
#### Hypervel's Default Middleware Groups

Hypervel includes predefined `web` and `api` middleware groups that contain common middleware you may want to apply to your web and API routes. Remember, Hypervel automatically applies these middleware groups to the corresponding `routes/web.php` and `routes/api.php` files:

<div class="overflow-auto">

| The `web` Middleware Group                                |
| --------------------------------------------------------- |
| `Hypervel\Cookie\Middleware\EncryptCookies`             |
| `Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse` |
| `Hypervel\Session\Middleware\StartSession`              |
| `Hypervel\View\Middleware\ShareErrorsFromSession`       |
| `Hypervel\Foundation\Http\Middleware\PreventRequestForgery` |
| `Hypervel\Routing\Middleware\SubstituteBindings`        |

</div>

<div class="overflow-auto">

| The `api` Middleware Group                         |
| -------------------------------------------------- |
| `Hypervel\Routing\Middleware\SubstituteBindings` |

</div>

You may enable optional middleware in the default groups using the `statefulApi`, `throttleApi`, and `authenticateSessions` methods:

```php
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->statefulApi();
    $middleware->throttleApi();
    $middleware->authenticateSessions();
})
```

API throttling uses the store registered for the named limiter, or your application's default rate limiter store. Please consult the [rate limiting documentation](/docs/{{version}}/rate-limiting#configuration) to learn how to configure stores.

If you would like to append or prepend middleware to these groups, you may use the `web` and `api` methods within your application's `bootstrap/app.php` file. The `web` and `api` methods are convenient alternatives to the `appendToGroup` method:

```php
use App\Http\Middleware\EnsureTokenIsValid;
use App\Http\Middleware\EnsureUserIsSubscribed;
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->web(append: [
        EnsureUserIsSubscribed::class,
    ]);

    $middleware->api(prepend: [
        EnsureTokenIsValid::class,
    ]);
})
```

You may even replace one of Hypervel's default middleware group entries with a custom middleware of your own:

```php
use App\Http\Middleware\StartCustomSession;
use Hypervel\Session\Middleware\StartSession;

$middleware->web(replace: [
    StartSession::class => StartCustomSession::class,
]);
```

Or, you may remove a middleware entirely:

```php
$middleware->web(remove: [
    StartSession::class,
]);
```

If you need a middleware to run at a particular position within a group, you may use the `insertBeforeInGroup` and `insertAfterInGroup` methods:

```php
use App\Http\Middleware\EnsureUserIsSubscribed;
use Hypervel\Session\Middleware\StartSession;

$middleware->insertAfterInGroup('web', StartSession::class, EnsureUserIsSubscribed::class);
```

<a name="manually-managing-hypervels-default-middleware-groups"></a>
#### Manually Managing Hypervel's Default Middleware Groups

If you would like to manually manage all of the middleware within Hypervel's default `web` and `api` middleware groups, you may redefine the groups entirely. The example below will define the `web` and `api` middleware groups with their default middleware, allowing you to customize them as necessary:

```php
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->group('web', [
        \Hypervel\Cookie\Middleware\EncryptCookies::class,
        \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Hypervel\Session\Middleware\StartSession::class,
        \Hypervel\View\Middleware\ShareErrorsFromSession::class,
        \Hypervel\Foundation\Http\Middleware\PreventRequestForgery::class,
        \Hypervel\Routing\Middleware\SubstituteBindings::class,
        // \Hypervel\Session\Middleware\AuthenticateSession::class,
    ]);

    $middleware->group('api', [
        // \Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        // 'throttle:api',
        \Hypervel\Routing\Middleware\SubstituteBindings::class,
    ]);
})
```

> [!NOTE]
> By default, the `web` and `api` middleware groups are automatically applied to your application's corresponding `routes/web.php` and `routes/api.php` files by the `bootstrap/app.php` file.

<a name="middleware-aliases"></a>
### Middleware Aliases

You may assign aliases to middleware in your application's `bootstrap/app.php` file. Middleware aliases allow you to define a short alias for a given middleware class, which can be especially useful for middleware with long class names:

```php
use App\Http\Middleware\EnsureUserIsSubscribed;
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->alias([
        'subscribed' => EnsureUserIsSubscribed::class
    ]);
})
```

Each `alias()` call adds to the existing aliases. If you register the same name twice, the last registration wins.

Use the alias to assign middleware to a route.

```php
Route::get('/profile', function () {
    // ...
})->middleware('subscribed');
```

For convenience, some of Hypervel's built-in middleware are aliased by default. For example, the `auth` middleware is an alias for the `Hypervel\Auth\Middleware\Authenticate` middleware. Below is a list of the default middleware aliases:

<div class="overflow-auto">

| Alias              | Middleware                                                                                                    |
| ------------------ | ------------------------------------------------------------------------------------------------------------- |
| `auth`             | `Hypervel\Auth\Middleware\Authenticate`                                                                     |
| `auth.basic`       | `Hypervel\Auth\Middleware\AuthenticateWithBasicAuth`                                                        |
| `auth.guard`       | `Hypervel\Auth\Middleware\UseGuard`                                                                         |
| `auth.session`     | `Hypervel\Session\Middleware\AuthenticateSession`                                                           |
| `cache.headers`    | `Hypervel\Http\Middleware\SetCacheHeaders`                                                                  |
| `can`              | `Hypervel\Auth\Middleware\Authorize`                                                                        |
| `guest`            | `Hypervel\Auth\Middleware\RedirectIfAuthenticated`                                                          |
| `password.confirm` | `Hypervel\Auth\Middleware\RequirePassword`                                                                  |
| `precognitive`     | `Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests`                                            |
| `signed`           | `Hypervel\Routing\Middleware\ValidateSignature`                                                             |
| `throttle`         | `Hypervel\Routing\Middleware\ThrottleRequests`                                                              |
| `verified`         | `Hypervel\Auth\Middleware\EnsureEmailIsVerified`                                                            |

</div>

<a name="sorting-middleware"></a>
### Sorting Middleware

Rarely, you may need your middleware to execute in a specific order but not have control over their order when they are assigned to the route. In these situations, you may specify your middleware priority using the `priority` method in your application's `bootstrap/app.php` file:

```php
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->priority([
        \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        \Hypervel\Cookie\Middleware\EncryptCookies::class,
        \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Hypervel\Session\Middleware\StartSession::class,
        \Hypervel\View\Middleware\ShareErrorsFromSession::class,
        \Hypervel\Auth\Middleware\UseGuard::class,
        \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
        \Hypervel\Routing\Middleware\ThrottleRequests::class,
        \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
        \Hypervel\Routing\Middleware\SubstituteBindings::class,
        \Hypervel\Auth\Middleware\Authorize::class,
    ]);
})
```

If you would like to add middleware to the existing priority list without replacing it, you may use the `prependToPriorityList` or `appendToPriorityList` methods. The `prependToPriorityList` method inserts the given middleware before another middleware, while the `appendToPriorityList` method inserts it after another middleware:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->prependToPriorityList(
        before: \Hypervel\Routing\Middleware\SubstituteBindings::class,
        prepend: \App\Http\Middleware\EnsureTokenIsValid::class,
    );

    $middleware->appendToPriorityList(
        after: \Hypervel\Routing\Middleware\SubstituteBindings::class,
        append: \App\Http\Middleware\EnsureUserIsSubscribed::class,
    );
})
```

The `before` and `after` arguments may also be an array of middleware classes.

<a name="middleware-parameters"></a>
## Middleware Parameters

Middleware can also receive additional parameters. For example, if your application needs to verify that the authenticated user has a given "role" before performing a given action, you could create an `EnsureUserHasRole` middleware that receives a role name as an additional argument.

Additional middleware parameters will be passed to the middleware after the `$next` argument:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserHasRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Hypervel\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, string $role): Response
    {
        if (! $request->user()->hasRole($role)) {
            // Redirect...
        }

        return $next($request);
    }
}
```

Middleware parameters may be specified when defining the route by separating the middleware name and parameters with a `:`:

```php
use App\Http\Middleware\EnsureUserHasRole;

Route::put('/post/{id}', function (string $id) {
    // ...
})->middleware(EnsureUserHasRole::class.':editor');
```

Multiple parameters may be delimited by commas:

```php
Route::put('/post/{id}', function (string $id) {
    // ...
})->middleware(EnsureUserHasRole::class.':editor,publisher');
```

<a name="terminable-middleware"></a>
## Terminable Middleware

Sometimes a middleware may need to do some work after the HTTP response has been sent to the browser. If you define a `terminate` method on your middleware, Hypervel will automatically call it after the response is sent to the browser:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TerminatingMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Hypervel\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Handle tasks after the response has been sent to the browser.
     */
    public function terminate(Request $request, Response $response): void
    {
        // ...
    }
}
```

The `terminate` method should receive both the request and the response. Once you have defined a terminable middleware, you should add it to the list of routes or global middleware in your application's `bootstrap/app.php` file.

By default, Hypervel shares one instance of each middleware between all of the requests handled by a worker, so you should not use the middleware's properties to pass data from the `handle` method to the `terminate` method. If you would like to do so, register the middleware with the [service container](/docs/{{version}}/container) using the container's `scoped` method. Each request will then use its own instance of the middleware for both methods. Typically this should be done in the `register` method of your `AppServiceProvider`:

```php
use App\Http\Middleware\TerminatingMiddleware;

/**
 * Register any application services.
 */
public function register(): void
{
    $this->app->scoped(TerminatingMiddleware::class);
}
```
