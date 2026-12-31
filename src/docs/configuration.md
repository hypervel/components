# Configuration

- [Introduction](#introduction)
- [Environment Configuration](#environment-configuration)
    - [Environment Variable Types](#environment-variable-types)
    - [Retrieving Environment Configuration](#retrieving-environment-configuration)
    - [Writing Environment Files](#writing-environment-files)
    - [Application ID](#application-id)
    - [Determining the Current Environment](#determining-the-current-environment)
    - [Encrypting Environment Files](#encrypting-environment-files)
- [Accessing Configuration Values](#accessing-configuration-values)
    - [Typed Configuration Values](#typed-configuration-values)
    - [Merging Framework Defaults](#merging-framework-defaults)
- [Configuration Caching](#configuration-caching)
- [Configuration Publishing](#configuration-publishing)
- [Debug Mode](#debug-mode)
- [Maintenance Mode](#maintenance-mode)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

All of the configuration files for the Hypervel framework are stored in the `config` directory. Each option is documented, so feel free to look through the files and get familiar with the options available to you.

These configuration files allow you to configure things like your database connection information, your mail server information, as well as various other core configuration values such as your application URL and encryption key.

Hypervel ships framework configuration defaults with the framework itself. Your application's `config` files override those defaults. Ordinary nested arrays and lists replace the framework value completely. Named registries such as authentication guards, cache stores, database connections, filesystem disks, log channels, mailers, and queue connections merge by entry name, but an application entry replaces the complete framework entry with the same name.

> [!NOTE]
> Configuration files are loaded in alphabetical order during application bootstrap. Cross-references via the `config` function depend on file load order, so you should prefer `env` or local PHP values inside configuration files.

<a name="the-about-command"></a>
#### The `about` Command

Run `about` to inspect application settings, drivers and cache status. If Hypervel cannot read the compiled view or AOP proxy directory, it reports `UNKNOWN` (`null` with `--json`).

```shell
php artisan about
```

If you're only interested in a particular section of the application overview output, you may filter for that section using the `--only` option:

```shell
php artisan about --only=environment
```

Or, to explore a specific configuration file's values in detail, you may use the `config:show` Artisan command:

```shell
php artisan config:show database
```

Use the `--json` option to read a configuration section or individual value from a script:

```shell
php artisan config:show database --json
php artisan config:show app.debug --json
```

Enum settings are displayed as `Class::Case`. In JSON, a backed enum uses its backing value and a unit enum uses its case name.

<a name="environment-configuration"></a>
## Environment Configuration

It is often helpful to have different configuration values based on the environment where the application is running. For example, you may wish to use a different cache driver locally than you do on your production server.

To make this a cinch, Hypervel utilizes the [DotEnv](https://github.com/vlucas/phpdotenv) PHP library. In a fresh Hypervel installation, the root directory of your application will contain a `.env.example` file that defines many common environment variables. During the Hypervel installation process, this file will automatically be copied to `.env`.

Hypervel's default `.env` file contains some common configuration values that may differ based on whether your application is running locally or on a production web server. These values are then read by the configuration files within the `config` directory using Hypervel's `env` function.

If you are developing with a team, you may wish to continue including and updating the `.env.example` file with your application. By putting placeholder values in the example configuration file, other developers on your team can clearly see which environment variables are needed to run your application.

> [!NOTE]
> Any variable in your `.env` file can be overridden by external environment variables such as server-level or system-level environment variables.

<a name="environment-file-security"></a>
#### Environment File Security

Your `.env` file should not be committed to your application's source control, since each developer / server using your application could require a different environment configuration. Furthermore, this would be a security risk in the event an intruder gains access to your source control repository, since any sensitive credentials would get exposed.

However, it is possible to encrypt your environment file using Hypervel's built-in [environment encryption](#encrypting-environment-files). Encrypted environment files may be placed in source control safely.

<a name="additional-environment-files"></a>
#### Additional Environment Files

At startup, `--env` selects the environment. If you omit it, Hypervel checks the external `APP_ENV` variable. For example, `php artisan serve --env=staging` selects `.env.staging`. If that file is missing, Hypervel uses the configured base file (normally `.env`), even if `APP_ENV` names another environment. External variables still override values in the file.

Supply a nonblank name with `--env`. The value `0` is a valid name. Arguments after `--` do not select an environment.

<a name="environment-variable-types"></a>
### Environment Variable Types

All variables in your `.env` files are typically parsed as strings, so some reserved values have been created to allow you to return a wider range of types from the `env()` function:

<div class="overflow-auto">

| `.env` Value | `env()` Value |
| ------------ | ------------- |
| true         | (bool) true   |
| (true)       | (bool) true   |
| false        | (bool) false  |
| (false)      | (bool) false  |
| empty        | (string) ''   |
| (empty)      | (string) ''   |
| null         | (null) null   |
| (null)       | (null) null   |

</div>

If you need to define an environment variable with a value that contains spaces, you may do so by enclosing the value in double quotes:

```ini
APP_NAME="My Application"
```

<a name="retrieving-environment-configuration"></a>
### Retrieving Environment Configuration

Read environment variables with `env()` in configuration files. Hypervel loads them when each worker boots. The second argument supplies the default when the variable is missing.

Use a boolean filter for flags. A PHP boolean cast turns the string `off` into `true`.

```php
'debug' => filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
    ?? throw new InvalidArgumentException('APP_DEBUG must be a boolean.'),
```

The shipped `APP_DEBUG`, `AUTH_USER_CACHE_ENABLED`, `SANCTUM_CACHE_ENABLED` and `PASSPORT_CACHE_ENABLED` settings default to false. Use `true`, `yes`, `on` or `1` to enable them. Use `false`, `no`, `off`, `0` or a blank value to disable them. The filter ignores case. Unrecognized text stops configuration loading and the error names the variable.

For comma-separated environment values, you may use the `env_array` function. Values are trimmed, empty values are removed, and missing, `null`, or `empty` environment values return the default array:

```php
'allowed_origins' => env_array('APP_ALLOWED_ORIGINS', ['https://example.com']),
```

For values that must be present while configuration files are loading, you may use the `env_or_fail` function:

```php
'secret' => env_or_fail('STRIPE_SECRET'),
```

If the required environment variable is missing, application boot will fail.

<a name="writing-environment-files"></a>
### Writing Environment Files

Use `Env::writeVariables()` to update an existing file from an installer or command. Pass strings, integers, floats or booleans. Strings are literal, including `${NAME}`. Use `EnvTemplate` for values that Dotenv should expand when it loads the file. Supply the referenced variables first.

```php
use Hypervel\Support\Env;
use Hypervel\Support\EnvTemplate;

Env::writeVariables([
    'REVERB_HOST' => 'ws.example.com',
    'REVERB_PORT' => 443,
    'VITE_SOCKET_URL' => new EnvTemplate('wss://${REVERB_HOST}:${REVERB_PORT}'),
], $app->environmentFilePath());
```

For one value, use `Env::writeVariable('APP_DEBUG', false, $path, overwrite: true)`. Both methods fill missing or empty entries. Pass `overwrite: true` to replace a nonempty value. Only the last assignment of a repeated name is updated. The writer preserves indentation, `export`, trailing comments and line endings. If Dotenv rejects an entry, the writer reports its line number and leaves the file unchanged.

Pass plain variable names such as `APP_NAME`. Dotenv must accept the name unchanged. A bad name anywhere in a batch prevents the entire write.

Dotenv expands references in file order. The writer moves an updated template after the variables it references. If that would move it past another entry that uses it, the entire write fails. Move the dependencies above the template and try again.

Writing changes the file only. The [reserved values](#environment-variable-types) still apply when reading with `env()`. Rebuild cached configuration and restart long-running processes to pick up changes.

<a name="application-id"></a>
### Application ID

Hypervel uses the `APP_ID` environment variable as the stable, machine-readable identifier for your application. This value is used by default to isolate infrastructure names such as Redis prefixes, cache prefixes, session cookie names, Horizon prefixes, and Scout index prefixes.

If `APP_ID` is not defined, Hypervel will derive the application ID from your `APP_NAME` value. When defining `APP_ID` directly, the value must contain only lowercase letters, numbers, and underscores:

```ini
APP_NAME="My Application"
# APP_ID=my_application
```

At runtime, you should read this value from configuration using `config()->string('app.id')` instead of calling `app_id()` directly. The `app_id()` helper is intended for configuration defaults while configuration files are loading. Once configuration is loaded or cached, reading `app.id` avoids re-reading environment values and re-normalizing the identifier:

```php
$id = config()->string('app.id');
```

<a name="determining-the-current-environment"></a>
### Determining the Current Environment

The current application environment is determined via the `APP_ENV` variable from your `.env` file. You may access this value via the `environment` method on the `App` [facade](/docs/{{version}}/facades):

```php
use Hypervel\Support\Facades\App;

$environment = App::environment();
```

You may also pass arguments to the `environment` method to determine if the environment matches a given value. The method will return `true` if the environment matches any of the given values:

```php
if (App::environment('local')) {
    // The environment is local
}

if (App::environment(['local', 'staging'])) {
    // The environment is either local OR staging...
}
```

> [!NOTE]
> The current application environment detection can be overridden by defining a server-level `APP_ENV` environment variable.

<a name="encrypting-environment-files"></a>
### Encrypting Environment Files

Unencrypted environment files should never be stored in source control. However, Hypervel allows you to encrypt your environment files so that they may safely be added to source control with the rest of your application.

<a name="encryption"></a>
#### Encryption

To encrypt an environment file, you may use the `env:encrypt` command:

```shell
php artisan env:encrypt
```

Running the `env:encrypt` command will encrypt your `.env` file and place the encrypted contents in an `.env.encrypted` file. The decryption key is presented in the output of the command and should be stored in a secure password manager. If you would like to provide your own encryption key you may use the `--key` option when invoking the command. A key you provide is not printed in the command's output:

```shell
php artisan env:encrypt --key=3UVsEgGVK36XN82KKeyLFMhvosbZN1aF
```

> [!NOTE]
> The length of the key provided should match the key length required by the encryption cipher being used. By default, Hypervel will use the `AES-256-CBC` cipher which requires a 32 character key. You are free to use any cipher supported by Hypervel's [encrypter](/docs/{{version}}/encryption) by passing the `--cipher` option when invoking the command.

If your application has multiple environment files, such as `.env` and `.env.staging`, you may specify the environment file that should be encrypted by providing the environment name via the `--env` option:

```shell
php artisan env:encrypt --env=staging
```

To overwrite an existing encrypted environment file, provide the `--force` option:

```shell
php artisan env:encrypt --force
```

Readable files can instead be [updated while preserving unchanged values](#updating-readable-environment-files).

To delete the original environment file after writing the encrypted file, provide the `--prune` option:

```shell
php artisan env:encrypt --prune
```

<a name="readable-variable-names"></a>
#### Readable Variable Names

When encrypting your environment file, you may use the `--readable` option to retain visible variable names while encrypting their values:

```shell
php artisan env:encrypt --readable
```

This will produce an encrypted file with the following format:

```ini
APP_NAME=eyJpdiI6...
APP_ENV=eyJpdiI6...
APP_KEY=eyJpdiI6...
APP_DEBUG=eyJpdiI6...
APP_URL=eyJpdiI6...
```

Using the readable format allows you to see which environment variables exist without exposing sensitive data. It also makes reviewing pull requests much easier since you can see which variables were added, removed, or renamed without needing to decrypt the file.

When decrypting environment files, Hypervel automatically detects which format was used, so no additional options are needed for the `env:decrypt` command.

> [!NOTE]
> When using the `--readable` option, comments and blank lines from the original environment file are not included in the encrypted output.

<a name="updating-readable-environment-files"></a>
#### Updating Readable Environment Files

When updating a readable encrypted environment file, Hypervel preserves unchanged values and removes variables that no longer exist in the source environment file:

```shell
php artisan env:encrypt --readable --key=3UVsEgGVK36XN82KKeyLFMhvosbZN1aF
```

The encrypted file will be created if it does not exist. When updating an existing file, provide the same encryption key and cipher used to create it. If the file cannot be decrypted, the command will fail without overwriting it.

To encrypt all values again, use the `--force` option. This allows you to change the encryption key or replace an invalid encrypted file:

```shell
php artisan env:encrypt --readable --force --key=3UVsEgGVK36XN82KKeyLFMhvosbZN1aF
```

<a name="decryption"></a>
#### Decryption

To decrypt an environment file, you may use the `env:decrypt` command. This command requires a decryption key, which Hypervel will retrieve from the `HYPERVEL_ENV_ENCRYPTION_KEY` environment variable:

```shell
php artisan env:decrypt
```

Or, the key may be provided directly to the command via the `--key` option:

```shell
php artisan env:decrypt --key=3UVsEgGVK36XN82KKeyLFMhvosbZN1aF
```

By default, `env:decrypt` restores the selected file under its original name. For example, `.env.staging.encrypted` becomes `.env.staging`. Omit optional arguments to use their defaults. The commands reject missing values for `--env`, `--key`, `--path` and `--filename` so a blank value cannot redirect a write or select another key.

The `--cipher` option may be provided to the `env:decrypt` command in order to use a custom encryption cipher:

```shell
php artisan env:decrypt --key=qUWuNRdfuImXcKxZ --cipher=AES-128-CBC
```

If your application has multiple environment files, such as `.env` and `.env.staging`, you may specify the environment file that should be decrypted by providing the environment name via the `--env` option:

```shell
php artisan env:decrypt --env=staging
```

In order to overwrite an existing environment file, you may provide the `--force` option to the `env:decrypt` command:

```shell
php artisan env:decrypt --force
```

You may also write the decrypted environment file to a different path or filename using the `--path` and `--filename` options:

```shell
php artisan env:decrypt --path=/secure/envs --filename=.env
```

<a name="accessing-configuration-values"></a>
## Accessing Configuration Values

Use the `Config` facade or the `config()` helper to read a setting by its file name and key using "dot" syntax. Choose a [typed getter](#typed-configuration-values) that accepts the setting's values:

```php
use Hypervel\Support\Facades\Config;

$timezone = Config::string('app.timezone');
$debug = config()->boolean('app.debug');
```

You may also read a value without checking its type using `Config::get('app.timezone')` or `config('app.timezone')`. Hypervel's PHPStan extension reports untyped config reads by default. See [Typed Configuration Getters](/docs/{{version}}/static-analysis#typed-configuration-getters) for exceptions and how to turn the check off.

To set configuration values at runtime, you may invoke the `Config` facade's `set` method or pass an array to the `config` function:

```php
Config::set('app.timezone', 'America/Chicago');

config(['app.timezone' => 'America/Chicago']);
```

> [!WARNING]
> In Hypervel's Swoole workers, runtime configuration mutations are process-global within the worker. Every concurrent coroutine in that worker may observe the changed value, so you should only mutate configuration during bootstrapping or tests. For request-specific state, use request data, middleware-managed state, or coroutine context instead.

<a name="typed-configuration-values"></a>
### Typed Configuration Values

Typed configuration methods are useful when a value must contain one particular type. These methods are available through an injected configuration repository, the `Config` facade, and the `config()` helper:

```php
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Facades\Config;

function settings(Repository $config): array
{
    return [
        'timezone' => $config->string('app.timezone'),
        'debug' => Config::boolean('app.debug'),
        'providers' => config()->array('app.providers'),
    ];
}
```

The available methods are `string`, `integer`, `float`, `boolean`, `array`, `collection`, and `enum`. When no default is supplied, a missing key or wrong type causes Hypervel to throw an `InvalidArgumentException` that names the full configuration key.

Use `enum` with the enum class to retrieve a case. A backed enum accepts either the case itself or its exact string or integer value. For example, a setting can take its value from an environment variable:

```php
// config/billing.php
'currency' => env('BILLING_CURRENCY', 'USD'),
```

```php
$currency = Config::enum('billing.currency', Currency::class);
```

When supplying a default to the getter, pass a case of the requested enum, such as `Config::enum('billing.currency', Currency::class, Currency::Usd)`. For integer-backed enums, the backing value must be an integer. For enums without backing values, store the case itself in your configuration file.

When a setting accepts null, use `nullableString`, `nullableInteger`, `nullableFloat`, `nullableBoolean`, `nullableArray`, or `nullableEnum`. The key must exist unless you supply a default. For example, the shipped session configuration defines a cookie domain, which may be null. An application may also define an optional audit log channel:

```php
$domain = config()->nullableString('session.domain');
$channel = Config::nullableArray('logging.channels.audit', null);
```

A configured null is returned even when you supply a non-null default. A closure default is called only when the key is absent. The getter checks the resulting value and throws if it has the wrong type. Use `get()` for settings that accept several types no single getter covers, such as an editor name or an array of editor options.

Stable public options remain discoverable through their configuration file or relevant feature documentation. Optional options may appear as commented examples instead of active keys, and their documentation explains what omission or null means. Defaults for required options belong in the configuration file instead of being repeated at each read; deliberately optional settings keep a single source fallback.

<a name="merging-framework-defaults"></a>
### Merging Framework Defaults

When your application replaces a nested configuration array, the application array replaces the entire framework array. Hypervel does not recursively merge its individual options. Therefore, your array should contain every required option from the current framework configuration; documented optional members may remain omitted. Lists are also replaced completely, so an empty application list may intentionally clear a framework list.

For named groups such as authentication guards, cache stores, database connections, filesystem disks, log channels, mailers, and queue connections, Hypervel merges the names while replacing the contents of any matching name. For example, adding a new database connection preserves the other connections. However, replacing `database.connections.mysql` replaces the entire MySQL connection array. Start with Hypervel's provided configuration for the selected driver, then apply your changes. If a required option is missing, Hypervel will report the missing option instead of quietly supplying another default.

This replacement behavior applies to named application configuration. Public methods such as `Cache::build()`, `Storage::build()`, `Log::build()`, and `Mail::build()` also accept arrays created directly in your application. These methods continue to supply their documented defaults when an optional value is omitted from such an array.

<a name="configuration-caching"></a>
## Configuration Caching

To give your application a speed boost, you should cache all of your configuration files into a single file using the `config:cache` Artisan command. This will combine all of the configuration options for your application into a single file which can be quickly loaded by the framework.

You should typically run the `php artisan config:cache` command as part of your production deployment process. The command should not be run during local development as configuration options will frequently need to be changed during the course of your application's development.

With cached configuration, normal requests and Artisan commands skip loading `.env`. The `env()` helper can still read external variables. Call `env()` only in configuration files and [read configuration values](#accessing-configuration-values) elsewhere.

`config:cache` rebuilds from source in a fresh process that reads the selected file again. `route:cache` uses cached configuration when present, so rebuild configuration before routes.

Start `config:cache`, `route:cache`, `optimize` and `doctor` in the target environment. Passing a different `--env` to an in-process call fails because the running application already selected its paths. Start a separate process instead, for example `php artisan optimize --env=staging`.

The `config:clear` command may be used to purge the cached configuration:

```shell
php artisan config:clear
```

Restart the server after rebuilding or clearing the configuration cache.

> [!WARNING]
> If you execute the `config:cache` command during your deployment process, you should be sure that you are only calling the `env` function from within your configuration files. Once the configuration has been cached, the `.env` file will not be loaded; therefore, the `env` function will only return external, system level environment variables.

<a name="configuration-publishing"></a>
## Configuration Publishing

Most of Hypervel's configuration files are provided by the framework defaults and do not need to be present in your application's `config` directory. When you need to customize one of these files directly, you may publish it to your application.

You may use the `config:publish` Artisan command to publish any configuration files that are not published by default:

```shell
php artisan config:publish

php artisan config:publish cache --force

php artisan config:publish --all
```

<a name="debug-mode"></a>
## Debug Mode

The `debug` option in your `config/app.php` configuration file determines how much information about an error is actually displayed to the user. By default, this option is set to respect the value of the `APP_DEBUG` environment variable, which is stored in your `.env` file.

> [!WARNING]
> For local development, you should set the `APP_DEBUG` environment variable to `true`. **In your production environment, this value should always be `false`. If the variable is set to `true` in production, you risk exposing sensitive configuration values to your application's end users.**

<a name="maintenance-mode"></a>
## Maintenance Mode

When your application is in maintenance mode, a custom view will be displayed for all requests into your application. This makes it easy to "disable" your application while it is updating or when you are performing maintenance. A maintenance mode check is included in the default middleware stack for your application. If the application is in maintenance mode, a `Symfony\Component\HttpKernel\Exception\HttpException` instance will be thrown with a status code of 503.

To enable maintenance mode, execute the `down` Artisan command:

```shell
php artisan down
```

If you would like the `Refresh` HTTP header to be sent with all maintenance mode responses, you may provide the `refresh` option when invoking the `down` command. The `Refresh` header will instruct the browser to automatically refresh the page after the specified number of seconds:

```shell
php artisan down --refresh=15
```

You may also provide a `retry` option to the `down` command, which will be set as the `Retry-After` HTTP header's value, although browsers generally ignore this header:

```shell
php artisan down --retry=60
```

The `retry` option may be specified as a number of seconds or as a date / time string:

```shell
php artisan down --retry="tomorrow 14:00"
```

You may run the `down` command again to change the maintenance mode options without bringing the application back online. The new options replace the previous ones, so include any options you want to keep, such as `secret` or `redirect`.

<a name="excluding-urls-from-maintenance-mode"></a>
#### Excluding URLs From Maintenance Mode

You may allow specific URLs during maintenance by configuring the `preventRequestsDuringMaintenance` method in your application's `bootstrap/app.php` file:

```php
use Hypervel\Foundation\Configuration\Middleware;

->withMiddleware(function (Middleware $middleware): void {
    $middleware->preventRequestsDuringMaintenance(except: [
        'webhooks/*',
    ]);
})
```

<a name="bypassing-maintenance-mode"></a>
#### Bypassing Maintenance Mode

To allow maintenance mode to be bypassed using a secret token, you may use the `secret` option to specify a maintenance mode bypass token:

```shell
php artisan down --secret="1630542a-246b-4b66-afa1-dd72a4c43515"
```

After placing the application in maintenance mode, you may navigate to the application URL matching this token and Hypervel will issue a maintenance mode bypass cookie to your browser:

```shell
https://example.com/1630542a-246b-4b66-afa1-dd72a4c43515
```

If you would like Hypervel to generate the secret token for you, you may use the `with-secret` option. The secret will be displayed to you once the application is in maintenance mode:

```shell
php artisan down --with-secret
```

When accessing this hidden route, you will then be redirected to the `/` route of the application. Once the cookie has been issued to your browser, you will be able to browse the application normally as if it was not in maintenance mode.

> [!NOTE]
> Your maintenance mode secret should typically consist of alpha-numeric characters and, optionally, dashes. You should avoid using characters that have special meaning in URLs such as `?` or `&`.

Hypervel stores the bypass token in a `hypervel_maintenance` cookie.

<a name="maintenance-mode-on-multiple-servers"></a>
#### Maintenance Mode on Multiple Servers

By default, Hypervel determines if your application is in maintenance mode using a file-based system. This means to activate maintenance mode, the `php artisan down` command has to be executed on each server hosting your application.

Alternatively, Hypervel offers a cache-based method for handling maintenance mode. This method requires running the `php artisan down` command on just one server. To use this approach, modify the maintenance mode variables in your application's `.env` file. You should select a cache `store` that is accessible by all of your servers. This ensures the maintenance mode status is consistently maintained across every server:

```ini
APP_MAINTENANCE_DRIVER=cache
APP_MAINTENANCE_STORE=database
```

Workers cache maintenance mode state in memory for performance. When using the cache driver, workers on other servers will refresh their cached state within the configured maintenance refresh interval. You may customize this interval in seconds using the `APP_MAINTENANCE_REFRESH_INTERVAL` environment variable; setting it to `0` disables automatic refreshes.

The `down` and `up` commands also request a [worker recycle](/docs/{{version}}/server#recycling-workers) on the local server. Each replacement worker reads the current maintenance state when it first needs it.

For isolated tests or single-process applications, the `array` driver keeps maintenance state in the current PHP process:

```ini
APP_MAINTENANCE_DRIVER=array
```

The `array` driver cannot coordinate maintenance mode across Swoole workers or between Artisan and the server process, so it should not be used for production multiworker applications.

<a name="pre-rendering-the-maintenance-mode-view"></a>
#### Pre-Rendering the Maintenance Mode View

When your application is in maintenance mode, Hypervel can render your `errors::503` view for each maintenance response. If you prefer, you may pre-render a maintenance mode view when the application enters maintenance mode. The rendered HTML will be stored in the maintenance payload and returned directly during maintenance:

```shell
php artisan down --render="errors::503"
```

If you need a static maintenance page that can be served when Hypervel itself is unavailable, you should configure that response in your reverse proxy or load balancer.

Requests that expect JSON ignore stored maintenance templates and redirects. They receive Hypervel's JSON maintenance response with the configured status and headers instead.

<a name="redirecting-maintenance-mode-requests"></a>
#### Redirecting Maintenance Mode Requests

While in maintenance mode, Hypervel will display the maintenance mode view for all application URLs the user attempts to access. If you wish, you may instruct Hypervel to redirect all requests to a specific URL. This may be accomplished using the `redirect` option. For example, you may wish to redirect all requests to the `/` URI:

```shell
php artisan down --redirect=/
```

<a name="disabling-maintenance-mode"></a>
#### Disabling Maintenance Mode

To disable maintenance mode, use the `up` command:

```shell
php artisan up
```

> [!NOTE]
> You may customize the default maintenance mode template by defining your own template at `resources/views/errors/503.blade.php`.

<a name="maintenance-mode-queues"></a>
#### Maintenance Mode and Queues

While your application is in maintenance mode, no [queued jobs](/docs/{{version}}/queues) will be handled. The jobs will continue to be handled as normal once the application is out of maintenance mode.

<a name="credits"></a>
## Credits

Hypervel Config began as a port of [Laravel Config](https://github.com/illuminate/config) and has been adapted for Hypervel's framework architecture and coroutine runtime.
