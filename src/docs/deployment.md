# Deployment

- [Introduction](#introduction)
- [Server Requirements](#server-requirements)
    - [Hypervel PHP Requirements](#hypervel-php-requirements)
    - [PHP Configuration](#php-configuration)
- [Server Configuration](#server-configuration)
    - [Nginx](#nginx)
    - [Nginx and WebSockets](#nginx-and-websockets)
    - [Running the Hypervel Server](#running-the-hypervel-server)
    - [Directory Permissions](#directory-permissions)
- [Optimization](#optimization)
    - [Caching Configuration](#optimizing-configuration-loading)
    - [Caching Events](#caching-events)
    - [Caching Routes](#optimizing-route-loading)
    - [Caching Views](#optimizing-view-loading)
    - [Autoloader Optimization](#autoloader-optimization)
- [Reloading Services](#reloading-services)
- [Debug Mode](#debug-mode)
- [The Health Route](#the-health-route)
- [Deploying With SonicStack](#deploying-with-sonicstack)

<a name="introduction"></a>
## Introduction

When you're ready to deploy your Hypervel application to production, there are some important things you can do to make sure your application is running as efficiently as possible. In this document, we'll cover some great starting points for making sure your Hypervel application is deployed properly.

<a name="server-requirements"></a>
## Server Requirements

Hypervel ships with its own Swoole-based application server, so your production server should run the long-running Hypervel server process instead of PHP-FPM.

<a name="hypervel-php-requirements"></a>
### Hypervel PHP Requirements

Your server must meet Hypervel's [installation requirements](/docs/{{version}}/installation#requirements), including the PHP version, the required PHP extensions, Swoole's build options, and the `swoole.use_shortname` setting. You can check the PHP version installed on your server with:

```shell
php -v
```

<a name="php-configuration"></a>
### PHP Configuration

Because Hypervel runs under the PHP CLI rather than PHP-FPM, configure your production CLI `php.ini` with Swoole short names disabled and OPcache enabled for the CLI:

```ini
swoole.use_shortname=Off
zend.assertions=-1

opcache.enable=1
opcache.enable_cli=1
opcache.validate_timestamps=0
opcache.file_update_protection=0
opcache.memory_consumption=256
opcache.max_accelerated_files=20000
```

> [!WARNING]
> PHP disables `opcache.enable_cli` by default. Without both `opcache.enable=1` and `opcache.enable_cli=1`, your server starts normally without any error, but runs without OPcache: PHP's optimizer and JIT do not run, and each worker separately compiles the classes it loads after startup.

Set `zend.assertions=-1` in production so PHP skips compiling assertions. With `0`, PHP still compiles assertions but skips execution. With `1`, the default when no value is configured, PHP also runs them.

Setting `opcache.validate_timestamps=0` avoids checking file timestamps on disk in production, since code changes already require a full server restart. Leave `validate_timestamps` enabled during local development. Size `opcache.memory_consumption` and `opcache.max_accelerated_files` to fit your application and its `vendor` directory.

By default, OPcache does not cache a file modified less than two seconds before the PHP process started. Since your server is one long-lived process, a file written after it starts is never cached. A Blade view compiled on first use is such a file, and PHP would parse it again every time the view is rendered until you restart the server. Setting `opcache.file_update_protection=0` lets OPcache cache these files. Hypervel writes compiled views atomically, so a partially written view is never cached.

To check CLI OPcache and PHP assertions during deployment, install [Doctor](/docs/{{version}}/doctor#installation) without `--dev`, run the following command in your production environment, and stop the deployment if it fails:

```shell
php artisan doctor --only=OpcacheIsEnabledForCli,PhpAssertionsAreDisabled --no-interaction
```

Doctor skips both checks in [local environments](/docs/{{version}}/doctor#environment-modes). In production, it fails if CLI OPcache is unavailable or disabled. It warns if PHP compiles assertions, OPcache checks file timestamps, or `opcache.file_update_protection` is nonzero.

<a name="server-configuration"></a>
## Server Configuration

Hypervel supports [direct TLS termination](/docs/{{version}}/server#tls-https), but for internet-facing production deployments, we recommend terminating TLS at a dedicated reverse proxy or load balancer.

<a name="nginx"></a>
### Nginx

If you are deploying your application to a server that is running Nginx, you may use the following configuration file as a starting point for configuring your web server. Most likely, this file will need to be customized depending on your server's configuration. **If you would like assistance in managing your server, consider using a fully-managed Hypervel platform like [SonicStack](https://sonicstack.io).**

Please ensure, like the configuration below, your web server proxies dynamic requests to your Hypervel server. The default Hypervel HTTP server listens on port `8000` and may be configured in your application's [`config/server.php`](/docs/{{version}}/server#configuration) file:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name example.com;
    root /srv/example.com/public;

    location / {
        try_files $uri @hypervel;
    }

    location @hypervel {
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffer_size 32k;
        proxy_buffers 8 32k;
        proxy_busy_buffers_size 64k;

        proxy_pass http://127.0.0.1:8000;
    }

    location ~ \.php$ {
        return 404;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

When using a web server such as Nginx, you should let the web server serve your application's static files directly and only proxy dynamic requests to Hypervel. This is more efficient than serving static files through PHP. When your web server serves static files as shown above, disable Swoole's built-in [static file handler](/docs/{{version}}/server#static-files) by setting `SERVER_STATIC_FILE_HANDLER=false`.

<a name="nginx-and-websockets"></a>
### Nginx and WebSockets

When proxying WebSocket connections, include the WebSocket upgrade headers in your Nginx configuration. This example forwards connections to a WebSocket server listening on port `8080`.

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name websocket.example.com;

    location / {
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "Upgrade";
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 60s;

        proxy_pass http://127.0.0.1:8080;
    }
}
```

<a name="running-the-hypervel-server"></a>
### Running the Hypervel Server

In production, your Hypervel server should be kept running by a process monitor, container orchestrator, or managed platform. The server may be started using the `serve` Artisan command:

```shell
php artisan serve
```

Consult the [server documentation](/docs/{{version}}/server) for configuring workers, listeners, TLS, [HTTP/2 stream cancellation](/docs/{{version}}/server#http2-stream-cancellation), [graceful shutdown](/docs/{{version}}/server#graceful-shutdown), and server lifecycle events.

<a name="directory-permissions"></a>
### Directory Permissions

Hypervel will need to write to the `bootstrap/cache` and `storage` directories, so you should ensure the user running the Hypervel server has permission to write to these directories.

<a name="optimization"></a>
## Optimization

When deploying your application to production, there are a variety of files that should be cached, including your configuration, events, routes, and views. Hypervel provides a single, convenient `optimize` Artisan command that will cache all of these files. This command should typically be invoked as part of your application's deployment process:

```shell
php artisan optimize
```

The `optimize:clear` command may be used to remove all of the cache files generated by the `optimize` command as well as all keys in the default cache driver:

```shell
php artisan optimize:clear
```

In the following documentation, we will discuss each of the granular optimization commands that are executed by the `optimize` command.

<a name="optimizing-configuration-loading"></a>
### Caching Configuration

When deploying your application to production, you should make sure that you run the `config:cache` Artisan command during your deployment process:

```shell
php artisan config:cache
```

This command will combine all of Hypervel's configuration files into a single, cached file, which greatly reduces the number of trips the framework must make to the filesystem when loading your configuration values.

> [!WARNING]
> If you execute the `config:cache` command during your deployment process, you should be sure that you are only calling the `env` function from within your configuration files. Once the configuration has been cached, the `.env` file will not be loaded and all calls to the `env` function for `.env` variables will return `null`.

<a name="caching-events"></a>
### Caching Events

You should cache your application's auto-discovered event to listener mappings during your deployment process. This can be accomplished by invoking the `event:cache` Artisan command during deployment:

```shell
php artisan event:cache
```

<a name="optimizing-route-loading"></a>
### Caching Routes

If you are building a large application with many routes, you should make sure that you are running the `route:cache` Artisan command during your deployment process:

```shell
php artisan route:cache
```

This command reduces all of your route registrations into a single method call within a cached file, improving the performance of route registration when registering hundreds of routes.

<a name="optimizing-view-loading"></a>
### Caching Views

When deploying your application to production, you should make sure that you run the `view:cache` Artisan command during your deployment process:

```shell
php artisan view:cache
```

This command precompiles all your Blade views so they are not compiled on demand, improving the performance of each request that returns a view.

<a name="autoloader-optimization"></a>
### Autoloader Optimization

When deploying to production, install your dependencies with an authoritative Composer class map:

```shell
composer install --no-dev --classmap-authoritative
```

Composer will then load classes only from its generated class map. This avoids filesystem searches for missing classes and stops long-running workers from keeping a record of every missing class name they look up, including names taken from request data. Classes added after the map is built can't be loaded until it is rebuilt. Hypervel's generated AOP proxies and class map overrides use their own loaders and are not affected. Leave this option off during local development so new classes load without rebuilding the map.

To check this during deployment, install [Doctor](/docs/{{version}}/doctor#installation) without `--dev`, run the following command against the built release in its production environment, and stop the deployment if it fails:

```shell
php artisan doctor --only=ComposerAutoloadIsAuthoritative --no-interaction
```

The check is skipped when Doctor runs in a [local environment](/docs/{{version}}/doctor#environment-modes).

<a name="reloading-services"></a>
## Reloading Services

> [!NOTE]
> When deploying to [SonicStack](https://sonicstack.io), it is not necessary to use the `reload` command, as gracefully reloading all services is handled automatically.

After deploying new code or configuration, gracefully restart the Hypervel server through your process monitor. Use a rolling restart across instances when the application must continue accepting traffic during deployment.

For queue workers, the scheduler, and services registered by packages, run:

```shell
php artisan reload
```

This signals queue workers to exit after their current job and interrupts the running scheduler. Configure a process monitor to restart long-running services when they exit.

<a name="debug-mode"></a>
## Debug Mode

The debug option in your `config/app.php` configuration file determines how much information about an error is actually displayed to the user. By default, this option is set to respect the value of the `APP_DEBUG` environment variable, which is stored in your application's `.env` file.

> [!WARNING]
> **In your production environment, this value should always be `false`. If the `APP_DEBUG` variable is set to `true` in production, you risk exposing sensitive configuration values to your application's end users.**

<a name="the-health-route"></a>
## The Health Route

Hypervel includes a built-in health check route that can be used to monitor the status of your application. In production, this route may be used to report the status of your application to an uptime monitor, load balancer, or orchestration system such as Kubernetes.

When your application's `bootstrap/app.php` file enables the health route, it is typically served at `/up`, which will return a 200 HTTP response if the application has booted without exceptions. Otherwise, a 500 HTTP response will be returned. You may configure the URI for this route in your application's `bootstrap/app.php` file:

```php
->withRouting(
    web: __DIR__.'/../routes/web.php',
    commands: __DIR__.'/../routes/console.php',
    health: '/up', // [tl! remove]
    health: '/status', // [tl! add]
)
```

When HTTP requests are made to this route, Hypervel will also dispatch a `Hypervel\Foundation\Events\DiagnosingHealth` event, allowing you to perform additional health checks relevant to your application. Within a [listener](/docs/{{version}}/events) for this event, you may check your application's database or cache status. If you detect a problem with your application, you may simply throw an exception from the listener.

When the request expects JSON, the health route returns a JSON object containing a `status` value of `up` or `down`. The response uses the same 200 or 500 HTTP status code as the HTML response:

```json
{"status":"up"}
```

<a name="deploying-with-sonicstack"></a>
## Deploying With SonicStack

If you would like a fully-managed, auto-scaling deployment platform tuned for Hypervel, check out [SonicStack](https://sonicstack.io). SonicStack is a robust deployment platform for Hypervel applications, offering managed compute, databases, caches, and object storage.

Launch your Hypervel application on SonicStack and fall in love with the scalable simplicity. Because SonicStack is built and maintained by the Hypervel team, it works seamlessly with the framework and directly supports the framework's ongoing development.
