# Modules

- [Introduction](#introduction)
- [Creating Modules](#creating-modules)
    - [Configuration](#configuration)
    - [Setup in Existing Applications](#setup-in-existing-applications)
- [Directory Structure](#directory-structure)
- [Service Providers](#service-providers)
- [Dependencies and Load Order](#dependencies-and-load-order)
- [Disabling Modules](#disabling-modules)
- [Inspecting Modules](#inspecting-modules)
- [Generators and Artisan Commands](#generators-and-artisan-commands)
- [Testing](#testing)
    - [Testing Without Unrelated Modules](#testing-without-unrelated-modules)
    - [Running Module Tests in CI](#running-module-tests-in-ci)
- [Frontend Pages](#frontend-pages)
- [Boundaries and Static Analysis](#boundaries-and-static-analysis)
- [Syncing Modules](#syncing-modules)
- [Removing Modules](#removing-modules)
- [Deployment](#deployment)
- [Extracting to a Package](#extracting-to-a-package)

<a name="introduction"></a>
## Introduction

Hypervel includes built-in support for modular monoliths. You can organize your application into self-contained modules under the `modules` directory without maintaining custom bootstrapping code, separate autoloaders, or manual service provider registration.

Each module is a standard Composer package with `"type": "hypervel-module"` installed through a local `modules/*` path repository. Because modules are real Composer packages, autoloading, provider discovery, PHPUnit, PHPStan, and IDEs understand them automatically. Hypervel wires each module's configuration, routes, views, translations, migrations, commands, and event listeners by convention based on its package type, so a module keeps working with the same conventions if you later extract it to a standalone package.

<a name="creating-modules"></a>
## Creating Modules

To generate a new module, use the `make:module` Artisan command:

```shell
php artisan make:module blog
```

You may pass the name in any casing (such as `OrderManagement` or `order-management`). Hypervel normalizes the directory and package name to kebab-case (`order-management`) and the PHP namespace to StudlyCase (`OrderManagement`).

`modules.path` is relative to the Composer project root. In package development, module commands work on the package source and its `composer.json` even when the application runs in a separate writable directory.

The command writes only `composer.json` and runs `module:sync` to install the module through Composer. Create the files you need. For example, `php artisan make:model Post --module=blog --test` creates `src/Models/Post.php` and its feature test inside the module. Add `routes/web.php` directly for web routes.

> [!NOTE]
> Modules are discovered through Hypervel's package discovery. If your application's `composer.json` disables discovery for all packages (`"dont-discover": ["*"]`), `make:module` and `module:sync` will refuse to run until you allow module discovery.

To customize the manifest, run `php artisan stub:publish` and edit `stubs/module.composer.stub`.

<a name="configuration"></a>
### Configuration

Module defaults are configured in `config/modules.php`:

```php
return [
    'path' => 'modules',

    'namespace' => 'Modules',

    'vendor' => 'modules',

    'disabled' => env_array('MODULES_DISABLED'),
];
```

The `path`, `namespace`, and `vendor` options control where `make:module` creates new modules and how it names their packages and namespaces. If you plan to publish modules to a private or public registry later, set `vendor` and `namespace` to your organization's own names (for example, `acme` and `Acme`).

<a name="setup-in-existing-applications"></a>
### Setup in Existing Applications

New Hypervel applications come pre-configured for modules. If you are adding modules to an existing application, `make:module` and `module:sync` automatically add the `modules/*` path repository to your root `composer.json`. You should also make the following one-time updates:

Add the `Modules` test suite and source path to `phpunit.xml`:

```xml
<testsuites>
    <!-- ... -->
    <testsuite name="Modules">
        <directory>modules/*/tests</directory>
    </testsuite>
</testsuites>
<source>
    <include>
        <directory>app</directory>
        <directory>modules/*/src</directory>
    </include>
</source>
```

Add `modules` to `phpstan.neon` (and `App\Models\User` if your modules reference the application's user model, such as in policies):

```neon
parameters:
    level: 5
    paths:
        - app
        - config
        - modules
    moduleAllowedAppClasses:
        - App\Models\User
```

Add module paths to `vite.config.js` refresh globs and `resources/css/app.css` Tailwind sources:

```js
// vite.config.js
refresh: [
    // ...
    'modules/*/lang/**',
    'modules/*/resources/views/**',
    'modules/*/routes/**',
    'modules/*/src/View/Components/**',
],
```

```css
/* resources/css/app.css */
@source '../../modules/*/resources/**/*.blade.php';
@source '../../modules/*/resources/**/*.js';
```

<a name="directory-structure"></a>
## Directory Structure

A module follows the layout of a standalone Hypervel package. Every directory and file other than `composer.json` is optional — if a path does not exist, Hypervel simply skips that convention:

```text
modules/blog/
├── composer.json
├── config/blog.php                  Merged into config('blog')
├── database/
│   ├── factories/                   Modules\Blog\Database\Factories
│   ├── migrations/                  Loaded automatically
│   └── seeders/                     Modules\Blog\Database\Seeders
├── lang/                            trans('blog::messages.welcome') and JSON files
├── resources/
│   ├── js/pages/                    Inertia pages ('blog::posts/index')
│   └── views/                       view('blog::posts.index'), <x-blog::alert />
├── routes/
│   ├── web.php                      Loaded with the `web` middleware group
│   ├── api.php                      Loaded with the `api` middleware group and API prefix
│   ├── console.php                  Closure commands and scheduled tasks
│   └── channels.php                 Broadcast channel authorization callbacks
├── src/                             Modules\Blog
│   ├── Console/Commands/            Artisan commands discovered automatically
│   ├── Listeners/                   Event listeners discovered automatically
│   ├── Models/                      Models (also scanned by model:prune)
│   ├── Providers/BlogServiceProvider.php
│   └── View/Components/             Blade class components (<x-blog::alert />)
└── tests/                           Modules\Blog\Tests
```

A module's name is the last segment of its Composer package name (`modules/blog` becomes `blog`). Two discovered modules may not share the same name, and two enabled modules may not ship a configuration file with the same filename.

Configuration files in `config/*.php` are merged before package, module, and application service providers register. Your application can override any module configuration key by defining a matching file under the application's `config/` directory. Views can likewise be overridden by placing files in `resources/views/vendor/<module>/`.

Routes in `routes/api.php` and `routes/web.php` are loaded after all service providers boot (so route parameter patterns apply) and before the application's own route files (so an application catch-all route does not shadow module routes). Hypervel does not add a URL or route-name prefix automatically, leaving each module's route files in control of their own paths and names. Module routes are included when running `php artisan route:cache`.

Model factory guessing, factory model guessing, policy guessing, and form request model guessing all resolve within the owning module automatically. Policy guessing for a module model only considers policies inside that module rather than searching parent namespaces.

Each module's `composer.json` includes an explicit `"version"` so Composer can resolve local modules under `"minimum-stability": "stable"` regardless of your current Git branch, and maps the module's test namespace under `autoload` because Composer ignores `autoload-dev` outside the root package.

<a name="service-providers"></a>
## Service Providers

A module's service provider is a regular `Hypervel\Support\ServiceProvider`. It does not extend a module base class, and you do not need to call `loadRoutesFrom`, `loadViewsFrom`, or `loadMigrationsFrom` for the standard paths above — use the provider only for container bindings, observers, policies, custom route files, or other module-specific setup.

Hypervel registers service providers in four tiers:

1. Framework providers
2. Discovered third-party package providers
3. Module providers
4. Application providers

Because modules register after third-party packages and before `App\Providers\AppServiceProvider`, modules see everything registered by packages, and your application can still override bindings registered by modules.

Within a module, multiple providers are ordered by their `$priority` property (higher values register first), keeping the declared order for ties. A module does not require a service provider if it needs no custom bindings.

<a name="dependencies-and-load-order"></a>
## Dependencies and Load Order

When one module depends on another module or on a third-party package, declare it in that module's `composer.json`:

```json
{
    "name": "modules/billing",
    "type": "hypervel-module",
    "version": "1.0.0",
    "require": {
        "modules/blog": "*",
        "stripe/stripe-php": "^16.0"
    }
}
```

After editing a module's `composer.json`, run `php artisan module:sync` so Composer installs any newly required packages and refreshes the installed metadata.

If a module only needs another module inside its tests, declare that module in `require-dev`.

Hypervel loads modules in dependency order so a module always registers and boots after every module listed in its `require`. Independent modules are ordered by the highest `$priority` among their providers (defaulting to `0` when a module has no providers), and then alphabetically by module name.

Circular requirements between modules — whether direct or through intermediate modules — fail at application boot with an error naming the modules in the cycle.

<a name="disabling-modules"></a>
## Disabling Modules

Every module directory in your application is installed via Composer. To turn a module off in a given environment without removing it, list its name in `MODULES_DISABLED` (or in `config/modules.php` under `disabled`):

```ini
MODULES_DISABLED=billing,reports
```

Disabled modules are decided once when the worker boots. A disabled module registers no service providers, contributes no configuration, and has none of its routes, views, translations, migrations, commands, or listeners wired. Its classes remain autoloadable.

If an enabled module requires a disabled module, Hypervel stops the boot with an error naming both modules. A module that is expected to run without another module should not list it in `require`.

Setting `isEnabled()` to return `false` on a service provider inside a module skips only that provider — the module itself stays enabled and its convention paths continue to load. Always use `modules.disabled` to disable an entire module.

Names in `modules.disabled` that do not match any installed module are ignored at boot so you can disable a module before deploying its removal and clean up the environment variable afterward. To catch typos, `module:list`, `package:discover`, and `php artisan doctor` warn whenever `modules.disabled` contains an unrecognized name.

<a name="inspecting-modules"></a>
## Inspecting Modules

Use `module:list` to inspect all installed modules in their load order, including their package names, versions, paths, requirements, status (`enabled`, `disabled`, or `not installed`), and whether any module's `composer.json` has unsynced edits:

```shell
php artisan module:list
```

Pass `--json` for machine-readable output:

```shell
php artisan module:list --json
```

At runtime, you may inspect modules through the `Modules` facade (or by injecting `Hypervel\Support\Modules\ModuleRegistry`):

```php
use Hypervel\Support\Facades\Modules;

$modules = Modules::enabled();
$blog = Modules::find('blog');
$isEnabled = Modules::isEnabled('blog');
$dependencies = Modules::dependenciesOf('billing');
$owner = Modules::forClass(Post::class);
```

<a name="generators-and-artisan-commands"></a>
## Generators and Artisan Commands

Use `--module` (or `-M`) to [generate files](/docs/{{version}}/artisan#generator-destinations) in a local module using its namespace and paths.

```shell
php artisan make:model Post -mfs --module=blog
php artisan make:controller ShowPostController -M blog
php artisan make:migration create_posts_table --module=blog
php artisan make:policy PostPolicy --model=Post --module=blog
php artisan make:config blog --module=blog
php artisan make:test PostTest --module=blog
```

Nested generator calls (such as `make:model -mfs` or `--test`) automatically forward `--module` to the commands they invoke. View-generating commands (`make:component`, `make:mail`, `make:notification`, `make:view`) write views under the module's `resources/views` directory and reference them with the module's `blog::` view namespace. `make:provider --module=blog` adds the provider to the module's `composer.json`. When the module is installed in the project, Hypervel runs `module:sync` to refresh its metadata. A module you develop as the root package needs no sync.

To seed a module, generate its seeder and implement `run()` before running `db:seed`.

```shell
php artisan make:seeder DatabaseSeeder --module=blog
```

Other Artisan commands also support `--module`.

```shell
# Run the module's DatabaseSeeder or a specific seeder class.
php artisan db:seed --module=blog
php artisan db:seed --module=blog --class=PostSeeder

# List only routes defined by a module...
php artisan route:list --module=blog
```

To seed all modules during `php artisan db:seed` or `php artisan migrate:fresh --seed`, call each module's seeder from your application's `database/seeders/DatabaseSeeder.php`:

```php
$this->call([
    \Modules\Blog\Database\Seeders\DatabaseSeeder::class,
    \Modules\Billing\Database\Seeders\DatabaseSeeder::class,
]);
```

<a name="testing"></a>
## Testing

The application skeleton's `phpunit.xml` includes a `Modules` test suite pointing at `modules/*/tests`, so running `php artisan test` or `composer test` runs both your application tests and every module's tests.

To run tests for a single module, pass `--module` (or `-M`):

```shell
php artisan test --module=blog
php artisan test -M blog --filter=PostTest
```

<a name="testing-without-unrelated-modules"></a>
### Testing Without Unrelated Modules

To verify that a module does not rely on any undeclared module at runtime — such as through configuration keys, named routes, container bindings, or views — add `--without-unrelated-modules`:

```shell
php artisan test --module=blog --without-unrelated-modules
```

This sets `MODULES_DISABLED` in the test process to disable every installed module except the selected module, the modules listed in its `require` and `require-dev`, and their transitive dependencies.

> [!WARNING]
> `--without-unrelated-modules` refuses to run while configuration, routes, or events are cached, because those caches still reflect the full module set and bypass `MODULES_DISABLED`. Clear them with `php artisan config:clear`, `php artisan route:clear`, and `php artisan event:clear` (or `php artisan optimize:clear`) first.

<a name="running-module-tests-in-ci"></a>
### Running Module Tests in CI

You can combine `module:list --json` with `--without-unrelated-modules` to run each enabled local module's tests in its own isolated CI matrix job:

```yaml
jobs:
  discover:
    runs-on: ubuntu-latest
    outputs:
      modules: ${{ steps.modules.outputs.matrix }}
    steps:
      - uses: actions/checkout@v4
      - run: composer install --no-interaction --prefer-dist
      - id: modules
        run: |
          echo "matrix=$(php artisan module:list --json | jq -c '[.[] | select(.status == "enabled" and .local) | .name]')" >> "$GITHUB_OUTPUT"

  module-tests:
    needs: discover
    if: needs.discover.outputs.modules != '[]'
    strategy:
      fail-fast: false
      matrix:
        module: ${{ fromJson(needs.discover.outputs.modules) }}
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: composer install --no-interaction --prefer-dist
      - run: php artisan test --module=${{ matrix.module }} --without-unrelated-modules
```

<a name="frontend-pages"></a>
## Frontend Pages

When `hypervel/inertia` is installed, Hypervel registers each enabled module's `resources/js/pages` directory as an Inertia page namespace so you can render module pages with `module::page` names:

```php
use Hypervel\Inertia\Inertia;

return Inertia::render('blog::posts/index', [
    'posts' => $posts,
]);
```

Update your client-side Inertia page resolver to match namespaced module pages alongside your application pages:

```ts
import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';

const appPages = import.meta.glob('./pages/**/*.tsx');
const modulePages = import.meta.glob('../../modules/*/resources/js/pages/**/*.tsx');

createInertiaApp({
    resolve: (name) => {
        if (name.includes('::')) {
            const [module, page] = name.split('::');

            return resolvePageComponent(
                `../../modules/${module}/resources/js/pages/${page}.tsx`,
                modulePages,
            );
        }

        return resolvePageComponent(`./pages/${name}.tsx`, appPages);
    },
    // ...
});
```

<a name="boundaries-and-static-analysis"></a>
## Boundaries and Static Analysis

`hypervel/phpstan` enforces module boundaries automatically with four rules, all enabled by default:

| Diagnostic | Parameter | What it checks |
| --- | --- | --- |
| `hypervel.module.undeclaredDependency` | `checkModuleDependencies` | Code in module A references a class in module B without listing B in A's `require` (or `require-dev` for files under A's `tests/`). |
| `hypervel.module.internalAccess` | `checkModuleInternals` | Code outside module B references a class in B that is not part of its public API. Test files are skipped. |
| `hypervel.module.appDependency` | `noAppDependenciesInModules` | Module code references a class in the application namespace that is not listed in `moduleAllowedAppClasses`. Test files are skipped. |
| `hypervel.module.tableAccess` | `checkModuleTables` | A query-builder call names a table created by another module's migrations. Test files are skipped. |

A module's classes are private by default. A class is part of its module's public API when it either:

- Lives under one of the namespaces configured in `modulePublicNamespaces` (default: `Contracts`, `Data`, `Database\Seeders`, `Enums`, `Events`, `Exceptions`, `Facades`), or
- Carries an `@api` PHPDoc tag.

Adding `@internal` to a class marks it private even inside a public namespace.

The skeleton allows `App\Models\User` in `phpstan.neon` so a module policy generated with `--model` can use the default guard’s user type.

```neon
parameters:
    moduleAllowedAppClasses:
        - App\Models\User
```

If you move your `User` model into a module (such as `modules/users`), remove `moduleAllowedAppClasses` from `phpstan.neon`.

Static analysis covers every installed module whether or not it is enabled in the environment where PHPStan runs, so disabled modules keep their migrations, views, translations, and configuration known to PHPStan without running their providers or routes.

Boundary rules only analyze static class references and literal query-builder table names. Runtime coupling through config keys, route names, view names, container string keys, raw SQL, dynamic table names, or schema dumps is not detected statically — use [`test --module --without-unrelated-modules`](#testing-without-unrelated-modules) to catch runtime coupling. See the [Static Analysis documentation](/docs/{{version}}/static-analysis#module-boundaries) for full configuration and ignore guidance.

<a name="syncing-modules"></a>
## Syncing Modules

Composer caches each module's autoload map, requirements, and provider metadata when the package is installed. Whenever you edit a module's `composer.json` or copy an existing module directory into `modules/`, run:

```shell
php artisan module:sync
```

`module:sync` ensures the `modules/*` path repository is present in your root `composer.json`, installs any uninstalled module directories, refreshes any local modules whose `composer.json` changed, and rebuilds the package manifest.

If a module's `composer.json` is out of sync, `package:discover`, `module:list`, and `php artisan doctor` will warn you.

If a broken module manifest (such as a circular requirement or a manually deleted module directory) prevents Artisan from booting, run Composer directly to recover:

```shell
# Refresh a module after fixing its composer.json...
composer update modules/billing

# Remove a module whose directory was deleted by hand...
composer remove modules/billing
```

<a name="removing-modules"></a>
## Removing Modules

To uninstall and delete a local module, run:

```shell
php artisan module:remove billing
```

Pass `--force` to skip the confirmation prompt. Only local modules in a subdirectory of the project can be removed. `module:remove` refuses to remove a module that another installed module lists in `require` or `require-dev`, and refuses to remove vendor-installed modules (use `composer remove` for those).

> [!WARNING]
> `module:remove` deletes the module's directory and removes it from Composer, but it does not drop the module's database tables. Roll back or drop any tables the module created before removing it.

<a name="deployment"></a>
## Deployment

Because Composer installs local modules from the `modules/*` path repository, your `modules/` directory must exist on disk before `composer install` runs.

If your Dockerfile installs Composer dependencies in a separate layer before copying the rest of the application, copy `modules` alongside `composer.json` and `composer.lock`:

```dockerfile
COPY composer.json composer.lock ./
COPY modules ./modules
RUN composer install --no-dev --optimize-autoloader --no-interaction
COPY . .
```

<a name="extracting-to-a-package"></a>
## Extracting to a Package

Because a module is already a `"type": "hypervel-module"` Composer package and Hypervel wires conventions by package type rather than directory, extracting a module to its own repository requires only a few adjustments:

1. Move the module's directory to its own repository.
2. Delete the `"version"` field from the module's `composer.json` so tags control package versions.
3. Move the module's test PSR-4 mapping (for example, `Modules\\Blog\\Tests\\`) from `autoload` to `autoload-dev`.
4. Switch the module's test base class to `Hypervel\Testbench\TestCase` and enable package discovery in your test case (`protected bool $enablesPackageDiscoveries = true;` or `use WithWorkbench;`).

Testbench detects `"type": "hypervel-module"` on the root package under test, wires its config, views, translations, migrations, commands, routes, and listeners automatically, and keeps `hypervel/phpstan` boundary checks working in package mode.

Once published, require the extracted package in your application like any other Composer dependency. Because its package type remains `"hypervel-module"`, its routes, configuration, views, translations, migrations, commands, and listeners continue loading from `vendor/` without needing manual wiring in a service provider. If the extracted package ships Blade or JavaScript views styled with Tailwind CSS, or Inertia pages, add its `vendor/` path to your `resources/css/app.css` `@source` entries and Inertia page resolver.
