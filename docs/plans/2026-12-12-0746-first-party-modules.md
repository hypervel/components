# First-party modules for Hypervel

Worktree: `/home/binaryfire/workspace/contrib/hypervel/components-modules` (branch `feature/modules`). All paths below are relative to the repository root unless they start with `modules/` (an application path) or name the monorepo (`/home/binaryfire/workspace/monorepo`).

Status: complete (steps 1–17 done; consumer check across components and the monorepo required no changes).

## Goal

Make modular monoliths a built-in Hypervel feature: an application can split its code into self-contained modules that load without wiring code, can be generated and targeted from Artisan, have their boundaries checked by `hypervel/phpstan`, and can be moved to a standalone package with almost no changes.

Modules ship in the packages every application already installs (`hypervel/support`, `hypervel/foundation`, `hypervel/console`, `hypervel/database`), so they are part of `hypervel/framework` and need no opt-in.

## Design

### A module is a Composer package

A module is a Composer package with `"type": "hypervel-module"`. Local modules live in `modules/<name>` and are installed through one root path repository:

```json
"repositories": [
    {"type": "path", "url": "modules/*", "options": {"symlink": true}}
]
```

Why Composer:

- Autoloading, provider discovery (`extra.hypervel.providers`), test-state cleanup (`extra.hypervel.test-state`), PHPStan, PHPUnit and IDEs already understand installed packages. Nothing has to be re-implemented or kept in sync.
- A module has the same shape as a package, so moving it to its own repository is a move, not a rewrite.
- A module states what it needs, other modules and third-party packages, in its own `require`, and Composer installs it.

Composer is plumbing here, not something a developer operates:

- Every module directory is installed, meaning the root package requires it. Composer has no wildcard `require`, so each module needs its own entry; `make:module` and `module:sync` (step 9) add it.
- The Artisan commands in step 9 run Composer whenever the set of modules or a module's `composer.json` changes. For local modules a developer types `make:module`, `module:sync` and `module:remove`, not Composer commands. After a pull, the usual `composer install` installs modules a teammate added, like any other dependency.
- Composer is never the on/off switch. That is decided inside Hypervel (see "Load order and enable/disable").

Module behavior keys off the package **type**, not the directory. A `hypervel-module` package installed from a registry into `vendor/` gets the same conventions as one in `modules/`. This is what makes extraction work: the extracted package keeps loading its routes, config, views and so on without gaining a hand-written provider.

The module **name** is the last segment of the package name (`modules/blog` → `blog`). It is used for `--module=blog`, and as the view, Blade component and translation namespace (`blog::`). Two installed modules with the same name are an error at manifest build.

### Layout

```
modules/blog/
├── composer.json
├── config/blog.php                  merged into config('blog')
├── database/
│   ├── factories/                   Modules\Blog\Database\Factories
│   ├── migrations/                  loaded automatically
│   └── seeders/                     Modules\Blog\Database\Seeders
├── lang/                            trans('blog::messages.welcome')
├── resources/
│   ├── js/pages/                    Inertia pages: 'blog::posts/index'
│   └── views/                       view('blog::posts.index'), <x-blog::alert />
├── routes/
│   ├── web.php                      `web` middleware group
│   ├── api.php                      `api` middleware group + the app's API prefix
│   ├── console.php                  closure commands and schedule
│   └── channels.php                 broadcast channels
├── src/                             Modules\Blog
│   ├── Console/Commands/            discovered
│   ├── Listeners/                   discovered
│   ├── Models/
│   ├── Providers/BlogServiceProvider.php
│   └── View/Components/             <x-blog::alert />
└── tests/                           Modules\Blog\Tests
```

Every directory is optional. A missing file or directory means that convention is skipped.

```json
{
    "name": "modules/blog",
    "type": "hypervel-module",
    "version": "1.0.0",
    "require": {},
    "autoload": {
        "psr-4": {
            "Modules\\Blog\\": "src/",
            "Modules\\Blog\\Database\\Factories\\": "database/factories/",
            "Modules\\Blog\\Database\\Seeders\\": "database/seeders/",
            "Modules\\Blog\\Tests\\": "tests/"
        }
    },
    "extra": {
        "hypervel": {
            "providers": ["Modules\\Blog\\Providers\\BlogServiceProvider"]
        }
    }
}
```

Decisions in that file:

- **Explicit `version`.** Without it Composer guesses `dev-<current branch>`, which fails under `minimum-stability: stable`, changes `composer.lock` when the branch changes, and cannot be used by one module requiring another (stability flags only work in the root package). The root requires modules with `*`.
- **Tests namespace in `autoload`, not `autoload-dev`.** Composer ignores `autoload-dev` of every package except the root, so a module's shared test classes would not autoload. Verified: the entry is recorded in `installed.json` but not registered.
- **A module's dependencies go in its own `require`**, both other modules (`"modules/shared": "*"`) and third-party packages. Composer installs them, the framework orders and checks modules by them, and the PHPStan boundary rules read them. A module used only by this module's tests goes in `require-dev`. Composer does not install a non-root package's `require-dev`, but every local module is required by the root package, so it is installed anyway.

Extracting a module to a standalone package is: move the directory, delete `version`, move the tests mapping to `autoload-dev`, and switch its tests to Testbench.

### Wiring by convention, no base provider

The framework wires the layout above itself. A module's own service provider is an ordinary `ServiceProvider` for bindings and anything custom; it extends no module base class and has no parent calls to forget. This follows the application skeleton, where `routes/`, `config/` and `resources/views` work without provider code.

### Load order and enable/disable

Load order:

- Provider tiers become: framework → discovered packages → **modules** → application. Modules are application code, so they see everything packages registered, and application providers can still override them. Today a module's providers would sort in among vendor packages by package name.
- Inside the modules tier, a module registers after the modules it requires. Modules with no requirement between them are ordered by the highest `$priority` among their providers (higher first), then by name. A module's own providers are sorted by `$priority`, keeping the listed order for equal values, as discovered package providers are.
- Why dependency order: `boot()` methods run in registration order, so a module can rely on what the modules it requires did while booting.
- Two modules that require each other, directly or through other modules, fail the boot with a message naming the modules in the cycle. Composer itself allows circular requirements.

Enable/disable:

- Installed and enabled are different things. Every module directory is installed; uninstalling is for deleting a module (`module:remove`), not for switching it off.
- A module is disabled when it is listed in the `modules.disabled` config list (`MODULES_DISABLED=blog,shop`). That list is the only switch. A development-only module is listed there in the environments that must not load it.
- A name in the list that matches no installed module is ignored at boot. A module is removed from production by disabling it, deploying the removal and clearing the name afterwards, and `module:remove` runs Composer while the name is still listed, so failing would break both. A misspelled name leaves its module enabled, so `module:list`, `package:discover` and `doctor` report unknown names (steps 9 and 11).
- A provider's `isEnabled()` keeps its normal meaning inside a module: it skips that provider and nothing else. The module's routes, views, migrations and commands still load, so it is not a way to turn a module off.
- A disabled module registers no providers, gets none of its conventions wired and contributes no config. Its classes stay autoloadable.
- If an enabled module requires a disabled one, boot fails with a message naming both. A module that can work without another module must not require it.
- The set of enabled modules is fixed when the registry is built, before any provider registers, so `Modules::enabled()` gives the same answer everywhere.
- Enable/disable is boot-time only. Workers are long-lived, so there is no status file and no runtime toggle.

### Boundaries

Modules are only worth having if they stay separate, so `hypervel/phpstan` checks four things (step 12):

- **Dependencies are declared.** A module may use another module's classes only if its `composer.json` requires that module.
- **Internals are private by default.** From outside a module, only its public classes may be used: classes in its `Contracts`, `Data`, `Database\Seeders`, `Enums`, `Events`, `Exceptions` and `Facades` namespaces, plus any class marked `@api`. `@internal` makes a class private even in a public namespace. The application follows the same rule as other modules.
- **Tables are reached through public models.** Query-builder calls that name a table created by another module's migrations are reported.
- **Modules do not depend on the application.** Code in a module may not use classes in the application namespace, apart from an allow-list (`App\Models\User` is the usual entry).

Why private by default: with public by default, nothing gets marked and the rule reports nothing. Spring Modulith, Packwerk's privacy checks and Nx all treat a module's code as closed unless it is exported, for the same reason.

Tests are treated differently: a module's tests may use other modules' internals to arrange state, and may use modules from `require-dev`.

### Performance

Module metadata is stored in the existing package manifest (`bootstrap/cache/packages.php`). A worker builds the registry once at boot from that array, orders the modules, and does a few `is_file` / `is_dir` checks per module. Nothing runs per request. There is no module-specific cache file or cache command.

### Rejected

| Alternative | Why not |
|---|---|
| Separate `hypervel/modules` package and contracts | The registry is needed by `console`, `database`, `foundation`, `testing`, `tinker` and `phpstan`, so a separate package would be a hard dependency of all of them and of `DefaultProviders` anyway. One registry implementation needs no contract. |
| Detecting modules by directory (`modules/*`) instead of package type | An extracted module installed into `vendor/` would lose every convention and need a hand-written provider. |
| `module.json` + status JSON file (nwidart) | Duplicates `composer.json`, needs its own scanner and activator, and status files do not fit long-lived workers. |
| `wikimedia/composer-merge-plugin` (nwidart) | Third-party Composer plugin; modules stop being real packages, so discovery and test-state do not apply. |
| A first-party Composer plugin that requires every `modules/*` directory by itself | Needs `allow-plugins` trust, makes `composer.lock` depend on which directories exist, and Composer still has to run after a directory is added. `module:sync` adds the `require` entry and runs Composer in one step. |
| One root `Modules\\` PSR-4 entry | Fixes the layout, loses per-module metadata and dependencies, blocks extraction. |
| Registering module autoloading at runtime | Invisible to PHPStan, PHPUnit and IDEs. |
| Base `ModuleServiceProvider` class every module extends | Boilerplate per module plus the forgotten-`parent::boot()` bug nwidart documents. |
| Reading module `composer.json` files live at boot | The registry could then disagree with Composer's autoloader. Installed metadata stays the single source; drift is reported instead (steps 1 and 9). |
| A second cache file (`bootstrap/cache/modules.php`) with `module:cache` / `module:clear` | The package manifest is already built on every autoload dump and holds everything needed. A second cache adds commands, `optimize` ordering and a second thing to go stale. |
| `extra.hypervel.module.*` keys, `module:enable`, `module:disable` | More places to switch a module off. The config list is the one switch. |
| A provider's `isEnabled()` switching off its whole module (the first provider listed, a marked main provider, or any provider) | The first-listed rule breaks when the list is reordered, and a marker adds a class plus rules for none or several. Every variant gives `isEnabled()` a different meaning in a module than in a package and changes the set of enabled modules while providers register. Local modules are application code, so the config list covers the need. |
| Per-convention switches (`auto_discover.routes` and so on) | A missing file or directory already skips a convention. A module that wants different wiring uses other paths and its own provider. |
| A hook API for packages (`Modules::extend()`) | Packages read `Modules::enabled()` in `boot()`. Inertia does exactly that (step 11). |
| `module:install`, `module:migrate`, `module:make-*`, `module:show`, `module:check`, `module:graph` commands | `module:sync`, `--module` on the standard commands, `module:list`, boot-time checks and the pre-wired skeleton already do these jobs. |
| Booting without a module whose directory is missing | A deploy that lost a module would serve 404s instead of failing. The boot stops with a message that names the fix (step 2). |
| `--module` on `migrate`, `migrate:rollback`, `model:show`, `event:list` | Module migrations are part of the normal migration set and `--path` already limits a run. `model:show` takes a full class name, and `event:list` already filters with `--event` and `--listener`, which match a module's namespace. |
| `test --module` together with a test path | The command forwards the raw command line and cannot tell a path from an option's value. `--filter` narrows a module run to one test. |
| Naming the option `test --isolated` or `--without-other-modules` | `--isolated` already means "do not run while another instance is running" on `Isolatable` commands. "Other" reads as also switching off the modules the selected one requires, which stay on. |
| Supporting mirrored (copied) path repositories | Generators would write into the vendor copy, and every path check would need a second form. The repository entry pins `symlink: true`, which Composer cannot turn into a copy. |
| Per-test module attributes (`#[OnlyModules]`, `#[WithoutModules]`) | A test process caches the migrated database, in-memory database snapshots, config and routes for one application shape. Changing the module set per test would need every one of those keyed by module set. One module set per test process (`test --without-unrelated-modules`) needs none of it. |
| Public by default, private with `@internal` | Nothing gets marked, so the rule reports nothing. |
| New `#[PublicApi]` / `#[Internal]` attributes | `@api` and `@internal` are the existing PHPDoc tags with these meanings, and PHPStan marks its own extension API the same way. PhpStorm and PHPStan already act on `@internal` and would not see a new attribute, so both forms would have to be supported. PHP has no native attribute for either. |
| A PHPStan rule for circular module requirements | The boot already fails on a cycle, including the `package:discover` run after every Composer change. |
| Watching `modules/*/routes` in the watcher | The application's `routes` directory is not watched by default either; it is an opt-in path. |
| Tenancy integration | `hypervel/tenancy` scans no application paths. Which tenant may use a module's features is application logic (Pennant), not module loading. |

## Verified facts

Composer 2.11, PHP 8.5, throwaway project:

- A `modules/*` path repository with `symlink: true` installs each module as a relative symlink in `vendor/<vendor>/<name>`. With no module directories, `composer update` succeeds. With `symlink: true` Composer either links or fails; `COMPOSER_MIRROR_PATH_REPOS` cannot turn the link into a copy.
- `"type": "hypervel-module"` installs with Composer's default installer.
- `installed.json` records `type`, `install-path` (relative to `vendor/composer`), `dist.type: "path"`, `require`, `require-dev`, `autoload`, `autoload-dev` and `extra` for each module.
- A module required only by another module is installed. `composer remove` of a module another module requires leaves it installed and says so.
- PHP resolves the symlink: `__FILE__` and `ReflectionClass::getFileName()` report `…/modules/blog/src/Post.php`, not a vendor path. Composer's PSR-4 prefix directories keep the `vendor/composer/../modules/blog/src` form.
- After editing a module's `composer.json`, `composer dump-autoload` and `composer install` do not update `installed.json`. `composer require <package>:*` does, also when the root already requires the package, and it installs any requirements the module gained (modules and other packages). One `composer require` run can take new directories and changed modules together.
- After a module directory is deleted by hand, the link in `vendor/` dangles and `installed.json` still lists the package. `composer dump-autoload` succeeds; `composer install` and `composer require` (of any package) fail. `composer remove <package>` succeeds and clears the root `require` entry, the lock file and `installed.json`; the dangling link stays, and creating the module again afterwards still works.
- `composer install` fails (`Source path … is not found`) when a locked module's directory does not exist, so the `modules` directory must be in place before dependencies are installed.
- Without `version`, a module outside a tagged Git checkout resolves to `dev-main` and cannot be installed under `minimum-stability: stable`.

Framework:

- `PackageManifest::discoverInstalledPackages()` stores each package's `extra.hypervel` values plus `version`. It is also used, without an application, by `Testing\PHPUnit\TestStateRegistrars`.
- `Application::registerConfiguredProviders()` splits `app.providers` into framework and application providers and splices discovered providers, sorted by `$priority`, between them. `Application::discoverProviders()` is the only caller of `PackageManifest::providers()`. `Application::register()` accepts a provider instance, dedupes by class, and skips providers whose `isEnabled()` is false. Testbench registers providers through the same method.
- `package:discover` rebuilds the manifest inside `handle()`, after the application and its singletons were built from the previous manifest.
- `stub:publish` copies a flat list of stub files and creates no subdirectories.
- `ApplicationBuilder::withRouting()` keeps `$apiPrefix` inside the routing closure and registers the route provider in a `booting` callback, so it boots after every other provider. `RouteServiceProvider::beforeLoadingRoutes()` callbacks run just before that provider loads the application's routes; cached routes skip them. Nothing in `src` calls `beforeLoadingRoutes()` yet.
- Testbench does not call `withRouting()`. It registers `RouteServiceProvider` itself while booting, and `beforeLoadingRoutes()` callbacks run there too.
- `route:cache` collects routes from a freshly booted subprocess, so anything loaded through `beforeLoadingRoutes()` is cached.
- `EventServiceProvider::discoverEventsWithin()` returns the configured discovery paths or `app/Listeners`. Discovered events are part of `getEvents()`, so `event:cache` includes them. `addEventDiscoveryPaths()` called with nothing configured replaces the default instead of adding to it (same as Laravel); nothing in `src` calls it.
- `DiscoverEvents::classFromFile()`, `Foundation\Console\Kernel::commandClassFromFile()` and `Database\Console\PruneCommand::models()` each turn a file path into a class name by assuming the file is under `app/`.
- `Factory::resolveFactoryName()` maps a model outside the app namespace to `Database\Factories\<full class name>Factory`, and `Factory::modelName()` only looks in the app namespace.
- `Gate::guessPolicyName()` is relative to the model's own namespace and tries the deepest candidate first, so `Modules\Blog\Models\Post` resolves to `Modules\Blog\Policies\PostPolicy`. Its candidates go up to the first namespace segment. For an application class that is the application root; for a module class it is above the module (`Modules\Policies\PostPolicy`).
- `<x-blog::alert />` resolves an anonymous component through the view namespace (`blog::components.alert`), so `loadViewsFrom()` is enough; no `Blade::anonymousComponentPath()` call is needed.
- `GeneratorCommand` builds paths from `$this->hypervel->path()` / `getNamespace()` and `app_path()`. It already adds `--target-path` and `--target-namespace` to every generator through the input definition. There are 44 subclasses in `src`.
- `CallsCommands::call()`, `callSilent()` and `callSilently()` all go through `runCommand()`.
- No existing command defines a `module` option or argument, or an `-M` shortcut.
- `MigrationGeneratorCommand`, `MigrateMakeCommand`, `SeedCommand` and `TestCommandBase` (`src/testing/src/Console`) extend `Command`, not `GeneratorCommand`. `TestCommandBase::baseEnvironmentVariables()` sets the environment of the PHPUnit process. `phpunitArguments()` and `paratestArguments()` forward the raw command line minus the options named in their `filterForwardedArguments()` lists. Testbench's `package:test` shares the base class.
- ParaTest accepts one path argument; PHPUnit accepts several.
- A test process keeps `RefreshDatabaseState::$migrated`, in-memory database snapshots and `CachedState::$cachedConfig` / `$cachedRoutes` for the whole run. None is keyed by anything.
- `Tinker\ClassAliasAutoloader` reads `vendor/composer/autoload_classmap.php` and rejects classes whose mapped path is under the vendor directory. An entry in `tinker.alias` skips that check and the `tinker.dont_alias` check. Module classes are mapped through the vendor symlink. The first class with a given short name wins, and the classmap is sorted by class name.
- `RouteListCommand::isVendorRoute()` and AOP proxy generation (`Di\Bootstrap\GenerateProxies`) work from real file paths, so local modules count as application code and are proxied like any other class.
- `composer sync:skeleton-config` copies every file in `src/foundation/config` into the `config` directory of both skeletons and generates the stubs in `src/foundation/config-stubs`, following `bin/sync-skeleton-config/rules.php`. A new framework config file therefore appears in the skeletons too.
- Testbench's `PackageManifest` subclass can add the package under test as a manifest entry (`rootManifest`, `discoversRootPackage()`). `overrideApplicationBindings()` runs before providers register.
- The skeleton's `composer.json` uses `minimum-stability: dev`, `prefer-stable`, `optimize-autoloader` and runs `package:discover` after every autoload dump.
- `dogfood/` holds real Composer projects that install the framework through a path repository; `composer test:dogfood` installs and tests them.

`hypervel/phpstan` (PHPStan 2.4):

- It boots the application from `bootstrap/app.php` in whatever environment it runs in. Migration paths, view directories and translations are read from the booted migrator, view finder and translator, so what `loadMigrationsFrom()`, `loadViewsFrom()` and `loadTranslationsFrom()` registered is seen with no change. A module that is disabled in that environment registers none of it, while its source is still analysed.
- `ConfigSourceResolver` learns package config by parsing providers for `mergeConfigFrom()` calls with constant arguments. A call it cannot evaluate sets `unknownWrites`, and `ConfigParser` then stops typing config reads everywhere. A provider that merges files in a loop would do this to every application.
- `RuntimeInputs` is the result-cache dependency for everything read from the booted application. Its key covers `installed.json`, `installed.php`, the root `composer.json`, the package manifest, the files the boot included, the booted config directories and a list of files whose presence the boot checks.
- PHPStan's own cache treats a Composer metadata change as affecting only files that depend on a changed package, so a rule that reads module metadata must declare `RuntimeInputs` itself.
- `RestrictedClassNameUsageExtension` is called for every class-name use (including `new`, `extends`, type declarations, attributes, `instanceof`, `catch` and PHPDoc) with the scope and location, and returns at most one result. The scope it receives is `MutatingScope`, which implements `DependencyTracker`. `src/phpstan` does not use the extension point yet.
- PHPStan's built-in `@internal` check (`RestrictedInternalUsageHelper`) compares only the first namespace segment, so it treats `Modules\Blog` and `Modules\Billing` as the same package and reports nothing between modules.
- `ClassReflection::isInternal()` reads `@internal`. `@api` is read from `getResolvedPhpDoc()->getPhpDocNodes()`.
- Parameter-gated rules are registered with `#[Conditional(attribute: new AutowiredService, if: '%parameter%')]`.
- `ViewFileHelper` names only the root view directories for the unused-view rule and scans only those for the missing-translation rule. Namespaced view directories are scanned for usages only.
- `SchemaAggregator` builds tables from migration files handed to it one at a time by `MigrationHelper::aggregate()`, without recording which file created a table. Its result is cached by `MigrationCache` under a format version. `ModelPropertyHelper::trackSchemaDependency()` declares the migration inputs, for a class only.
- Schema tables are kept per connection under their physical names. A model's table is found with `ConnectionConfig::physicalTable()`, which applies the connection's prefix, then `SchemaConnection::findTableKey()`.
- Existing identifiers group related diagnostics under a shared segment (`hypervel.console.*`, `hypervel.cancellation.*`, `hypervel.uselessConstructs.*`).

## Implementation

### 1. Record modules in the package manifest

Why: the manifest is already built on every autoload dump and cached; storing module metadata there means no second scanner or cache.

How, in `src/foundation/src/PackageManifest.php`:

- In `discoverInstalledPackages()`, when a package's `type` is `hypervel-module`, add a `module` entry to its manifest record, set after the `extra.hypervel` spread so a package cannot supply its own:
  - `name`: last segment of the package name
  - `install_path`: Composer's `install-path` as-is (relative in installed manifests; Testbench passes an absolute root path in step 14)
  - `namespaces`: `autoload.psr-4`, each value normalized to a list of directories
  - `requires`: the keys of `require`
  - `dev_requires`: the keys of `require-dev`
  - `local`: `dist.type === 'path'`
  - `checksum`: an `xxh128` hash of `autoload`, `require`, `require-dev` (names lowercased and sorted, as Composer stores them, with their constraints) and `extra.hypervel`. The same method run on a module's current `composer.json` gives the same checksum unless one of these changed, which is how `outdatedModules()` below works. Hashing whole sections also catches constraint-only and `autoload.files` edits. `version` is left out: Composer guesses one for a module that declares none, so the two sides would never match.
- Put the extraction in a static method that takes a decoded package array (`PackageManifest::moduleMetadata()`), so Testbench (step 14) and `outdatedModules()` reuse it. The package type is the constant `Module::PACKAGE_TYPE`.
- Throw `UnexpectedValueException` when two discovered packages produce the same module name, naming both packages, and when a module maps no PSR-4 namespace, naming the package. The name check runs after the `dont-discover` filter, so a package that is not discovered cannot clash. Every convention that involves classes needs a namespace, and without the check the first failure is an obscure error at boot.
- Add `modules(): array` returning the records that have a `module` entry (package name → record). It goes through `getManifest()`, so `dont-discover` and the runtime ignore list apply to modules too. `providers()` is unchanged and still returns every discovered provider.
- Add the two checks that compare the module directories with what Composer installed. They are read on demand by the commands in step 9 and the diagnostic in step 11:
  - `outdatedModules(): array`: the package names of local modules whose current `composer.json` gives a different `checksum` than the manifest record.
  - `uninstalledModules(string $path): array`: the directories directly under the given path whose `composer.json` has the type `hypervel-module` and whose package is not in `installed.json`, keyed by package name. It reads Composer's file and not the manifest, because the manifest leaves out installed packages that are not discovered (`dont-discover` at any level, the runtime ignore list), and those would be reported for ever.
- Why on the manifest and not the registry: both need only the manifest records, and they have to work in a process that started before a sync. A registry cannot be built there, because it reads provider classes the running class loader does not know yet. `PackageManifest::build()` reads `installed.json` again without loading any class.

### 2. `Module` and `ModuleRegistry`

Why: one worker-lifetime answer to "which modules exist, in what order, where are they, which is enabled, which module owns this class or file". It lives in `hypervel/support` because `auth`, `console`, `database`, `testing`, `tinker`, `inertia` and `phpstan` need it and all already depend on `support`; the data comes from `foundation`.

How:

- `src/support/src/Modules/Module.php`: read-only value object with `name`, `package`, `version`, `requires` and `devRequires` (module names; packages that are not modules are dropped), `providers`, `local`, and:
  - `path(string $path = '')`: the module root (real path)
  - `namespace()`: the root namespace, which is the shortest PSR-4 prefix (the first declared when two are equally short)
  - `sourcePath(string $path = '')`: the first directory mapped to the root namespace (`src/`)
  - `classFromFile(string $file): ?string`: class name from the PSR-4 entry whose directory contains the file
- `src/support/src/Modules/ModuleRegistry.php`, constructed from `PackageManifest::modules()`, the vendor path and the disabled names. The constructor:
  - resolves each module root once with `realpath()` (using `$installPath` directly when absolute, otherwise `$vendorPath . '/composer/' . $installPath`), and throws `RuntimeException` when the directory does not exist. The message names the module, the path and the two fixes: `composer install` (the lock file changed, for example after switching branches) or `composer remove <package>` (the directory was deleted by hand). Without it the first failure is a type error or a missing provider class that says nothing about the cause;
  - orders the modules: a module after the modules in its `requires`; among modules that are ready at the same time, the one whose providers have the highest `$priority` first (read from each class's default property, as `Application::sortByPriority()` does; a module with no providers counts as `0`, the property's default, and a negative value is kept as it is; a disabled module also counts as `0`, so its provider classes are never loaded), then by name;
  - throws `LogicException` naming the modules when the requirements form a cycle;
  - throws `LogicException` naming both modules when an enabled module requires a disabled one.
- Registry methods:
  - `all()` (in load order), `enabled()`, `find(string $name): ?Module`, `findOrFail()`, `has()`, `isEnabled(string $name): bool`
  - `forClass(string $class): ?Module` (match against every PSR-4 prefix of every module, longest first, so a second prefix outside the root namespace still resolves), `forPath(string $path): ?Module` (deepest containing module), `classFromFile(string $path): ?string`
  - `dependenciesOf(string $name): array`: the modules it requires, directly and through other modules
  - `unknownDisabled(): array`: the disabled names that match no installed module, each once, in the order given. Names are compared exactly as given, so a name in the wrong case is reported instead of being treated as a match while its module stays enabled.
- Bind it in `Application::registerBaseBindings()` next to `PackageManifest`, as a class-name singleton whose closure reads `modules.disabled`. Provider registration itself needs it, so it cannot come from a provider. It is first resolved after configuration is loaded.
- `src/support/src/Facades/Modules.php` resolving `ModuleRegistry::class`, with its method docblock generated by `composer facade`.
- `src/foundation/config/modules.php` (framework base config), with Laravel-style section comments. Run `composer sync:skeleton-config` and `composer check:skeleton-config` afterwards, adding a rule in `bin/sync-skeleton-config/rules.php` if the generator needs one. Keys:
  - `path` => `'modules'`, `namespace` => `'Modules'`, `vendor` => `'modules'`: where and how `make:module` creates modules. A team that plans to publish modules sets `vendor`/`namespace` to its own (`acme`, `Acme`).
  - `disabled` => `env_array('MODULES_DISABLED')`, the existing helper for comma-separated values (it trims entries and drops empty ones).
- Worker-lifetime state: the registry is one container singleton and does not change after construction. It holds no static state, so it needs no `flushState()`.

### 3. Provider tiers

Why: see "Load order" above.

How, in `Application::registerConfiguredProviders()`: skip any provider in `app.providers` whose class belongs to a disabled module, then register the framework providers and the discovered package providers as today, then the modules tier, then the application providers. The modules tier goes through `ModuleRegistry::enabled()` in order and passes each module's providers, sorted with `sortByPriority()`, to `register()`.

`register()` skips a provider whose `isEnabled()` is false, as it does for every provider. That skips the provider only; its module stays enabled. Add to the `ServiceProvider::isEnabled()` docblock that this is so for a module's provider too, and that a module is turned off through `modules.disabled`. Bring the tier list in the `registerConfiguredProviders()` docblock and the `ServiceProvider::$priority` docblock up to date with the modules tier.

`Application::discoverProviders()` leaves out the providers of every installed module, enabled or not (`ModuleRegistry::all()`), so they cannot also load in the packages tier. A module needs no provider.

### 4. `ModulesServiceProvider`

Why: one framework provider wires every module, so modules need no wiring code and the behavior is identical for local and vendor-installed modules.

How: `src/foundation/src/Providers/ModulesServiceProvider.php`, added to `Support\DefaultProviders`. It uses the existing `ServiceProvider` helpers, so config caching, route caching and lazy resolution behave exactly as they do for packages.

`register()`, for every enabled module, and only when the configuration is not cached (the cache already holds the result, so no directory is scanned):

- `mergeConfigFrom()` for every `config/*.php`, keyed by file name. Running in the framework tier means the values exist before any package, module or application provider registers. The application overrides values by defining the same key in its own `config/<name>.php`.
- Throw `LogicException` naming both modules when two of these modules ship a config file with the same name. Without it the two files merge silently and the winner depends on load order.

Why disabled modules are left out: nothing reads their config, and a test run without unrelated modules (step 10) must fail when a module reads the config of a module it does not require.

`boot()`, for each enabled module, each only when the path exists:

| Path | Wiring |
|---|---|
| `resources/views` | `loadViewsFrom($path, $name)`. This also covers anonymous components in `resources/views/components` and application overrides in `resources/views/vendor/<name>`. |
| `src/View/Components` | `Blade::componentNamespace($namespace . 'View\\Components', $name)` |
| `lang` | `loadTranslationsFrom($path, $name)` and `loadJsonTranslationsFrom($path)` |
| `database/migrations` | `loadMigrationsFrom($path)` |
| `src/Console/Commands` | discovered by the console kernel before application paths |
| `routes/console.php` | loaded by the console kernel before application console routes |
| `routes/channels.php` | `require` in an application `booted` callback, as `withBroadcasting()` does |
| `routes/web.php`, `routes/api.php` | step 5 |

Blade registrations go through `callAfterResolving()` like `loadViewComponentsAs()`. Once the application has booted, the console kernel reads enabled modules' command directories and console route files in `discoverCommands()` before `$this->commandPaths` and `$this->commandRoutePaths`, so application commands override module commands of the same name.

The first four rows are a module's resources. One public method, `registerResources(Module $module)`, registers them; `boot()` calls it for each enabled module and `hypervel/phpstan` calls it for the others (step 12). It is marked `#[BootOnly]`, with a docblock saying that it registers on the worker-shared view, Blade, translator and migrator services.

### 5. Routes

Why: module routes must be registered after every provider has booted (so route patterns apply), before the application's routes (so an application catch-all does not shadow them), and API routes must share the application's API prefix. They must also load when the application is not built with `withRouting()`, which is the case in every Testbench test, including an extracted module's own suite.

How:

- `Foundation\Support\Providers\RouteServiceProvider`: add a static `$apiPrefix` with a `DEFAULT_API_PREFIX = 'api'` constant, a `#[BootOnly]` setter `setApiPrefix(string $prefix)` and a getter `apiPrefix()`, reset in `flushState()`. `ApplicationBuilder::withRouting()` calls the setter with its `$apiPrefix` argument, which keeps that argument the single source; the argument's default is the constant.
- `ModulesServiceProvider::boot()` registers one `RouteServiceProvider::beforeLoadingRoutes()` callback when any enabled module has a route file. It loads every module's `routes/api.php` with `Route::group(['middleware' => 'api', 'prefix' => RouteServiceProvider::apiPrefix(), '_module' => $name], $path)`, then every module's `routes/web.php` with `Route::group(['middleware' => 'web', '_module' => $name], $path)`, each in load order. API files go first because that is the order the application's own route files load in, and the `_module` action attribute lets `route:list --module` identify helper routes (`Route::view()`, `Route::redirect()`) and cached closures.
- No URL or name prefix is added for the module; the route file decides its own. Cached routes already contain module routes. A module that needs different middleware uses other file names and loads them from its provider.
- An application with no route provider at all loads no module routes, the same as its own.

### 6. Class discovery in modules

Why: the three path-to-class derivations assume `app/`, so module listeners, commands and prunable models are skipped or resolved to wrong class names.

How:

- `DiscoverEvents::classFromFile()`: after the `guessClassNamesUsing` callback check, return `ModuleRegistry::classFromFile()` when the file belongs to a module; otherwise the current logic.
- `Foundation\Console\Kernel::load()`: return `ModuleRegistry::classFromFile()` when the file belongs to a module, and lazily resolve `$this->app->getNamespace()` only when falling back to `commandClassFromFile()` (which keeps its upstream body). `PruneCommand::models()` also calls `getNamespace()` lazily only for files outside modules.
- `EventServiceProvider::discoverEventsWithin()`: append each enabled module's `sourcePath('Listeners')` that exists. This applies whether or not the application set custom discovery paths, and is skipped with the rest of discovery when it is disabled.
- `EventServiceProvider::addEventDiscoveryPaths()`: keep added paths in their own static list (reset in `flushState()`), and have `discoverEventsWithin()` return the configured paths or the default, then the added paths, then the module paths. Today the first `addEventDiscoveryPaths()` call silently drops `app/Listeners`, which contradicts the method's name and docblock. `setEventDiscoveryPaths()` and `withEvents(discover: [...])` keep replacing the default.
- `Foundation\Http\Concerns\InteractsWithModels::guessModelClass()`: when the form request class belongs to a module, try that module's `Models` namespace and then its root namespace before the application's.
- `Gate::guessPolicyName()`: when a registry is bound and the class belongs to a module, keep only the candidates that belong to the same module (`ModuleRegistry::forClass()` on each candidate name; no class is loaded). Without this, a module model that has no policy picks up a same-named class from above its module: a class in a `policies` module, or the application's own policy when modules share the application's root namespace. That is a wrong class used for authorization, and static analysis cannot see it. `guessPolicyNamesUsing()` still takes precedence, and classes outside modules are guessed as before.

### 7. Database

Why: factories, pruning and seeding all assume the application namespace.

How:

- `Factory::resolveFactoryName()`: when a registry is bound and the model belongs to a module, return `<module namespace>Database\Factories\<model name without the Models\ prefix>Factory`. `guessFactoryNamesUsing()` still takes precedence.
- `Factory::modelName()`: when the factory class belongs to a module, look for `<module namespace>Models\<name>` then `<module namespace><name>`. `#[UseModel]`, `$model` and `guessModelNamesUsing()` still take precedence.
- `PruneCommand`: without `--path`, scan `app/Models` plus each enabled module's `sourcePath('Models')`; resolve class names through `ModuleRegistry::classFromFile()` first. `app/Models` is left out when it does not exist and a module has models, so an application that keeps every model in modules can still prune.
- `db:seed --module=blog`: the `--class` default (the literal `Database\Seeders\DatabaseSeeder`) and class names without a namespace resolve in the module's `Database\Seeders` namespace. The check that hides progress output for the root seeder compares against that resolved default instead of the literal.
- `make:migration --module=blog` and the `*:table` generators: write to the module's `database/migrations`. In `MigrationGeneratorCommand` both `createBaseMigration()` and `migrationExists()` hardcode the application's directory.
- These three resolve the option through the `InteractsWithModules` trait from step 8.

### 8. `--module` on every generator

Why: one option on the base class covers all generators, including package-provided ones, instead of a subclass per command (internachi overrides 23 commands and rewrites paths by string replacement).

How:

- New trait `src/console/src/Concerns/InteractsWithModules.php` with `module(): ?Module`, which resolves the `--module` option through `ModuleRegistry::findOrFail()`, and `localModule(): ?Module`, which also fails with a clear message when the module is not local. Commands that write files (`GeneratorCommand`, `MigrationGeneratorCommand`, `MigrateMakeCommand`) and `TestCommand` use `localModule()`, because a module installed in `vendor/` must not be written to and ships no tests. `SeedCommand` and `RouteListCommand` use `module()`.
- The option is `--module=` with the shortcut `-M` everywhere it appears. In `src/console/src/GeneratorCommand.php`, add it next to `--target-path` / `--target-namespace`.
- With a module selected:
  - `rootNamespace()` returns the module namespace.
  - `getPath()` builds under `sourcePath()`.
  - `qualifyModel()`, `possibleEvents()` and `findAvailableModels()` look in the module's `Models` / `Events` directories. `findAvailableModels()` takes the source directory as a parameter, because `model:show` shares the `FindsAvailableModels` trait and has no module.
  - `viewPath()` returns the module's `resources/views`.
- Add protected helpers that return the module's location or the application's, and use them at every call site that currently hardcodes the application: `sourcePath()` (replaces `app_path()` / `$this->hypervel->path()`), `databasePath()`, `configPath()`, `testsPath()`.
- Override `runCommand()` to pass `--module` on to a called command that defines the option and was not given one. `call()`, `callSilent()` and `callSilently()` all go through it, so this covers `make:model -mfsc`, `CreatesMatchingTest` and every other nested generator call.
- Explicit `--target-path` / `--target-namespace` keep taking precedence.
- Custom stubs stay in the application's `stubs` directory. One set of stubs serves the application and its modules.

Sites that hardcode the application today (all move to `rootNamespace()` or the helpers above):

| Command | Site | With `--module` |
|---|---|---|
| `make:model` | `is_dir(app_path('Models'))`; factory import built from the literal `\Database\Factories\` | checks the module; imports `<module>Database\Factories\…` |
| `make:enum`, `make:interface`, `make:trait`, `make:scope` | `is_dir(app_path(…))` checks | look in the module |
| `make:controller` | form request namespace is the literal `App\Http\Requests` | `rootNamespace() . 'Http\Requests'` (also fixes applications with a custom namespace) |
| `make:listener` | `$this->hypervel->getNamespace()` when qualifying the event | `rootNamespace()` |
| `make:policy` | model and user model | the model is qualified in the module; the user model stays the configured auth provider model |
| `make:factory` | `databasePath() . '/factories'`, the literal `Database\Factories\`, `app_path('Models/')` | module `database/factories`, namespace `<module>Database\Factories` |
| `make:seeder` | `databasePath() . '/seeders'`, the literal `Database\Seeders\` | module `database/seeders`, namespace `<module>Database\Seeders` |
| `make:test` | `base_path('tests')` | module `tests/Feature` or `tests/Unit`, namespace `<module>Tests` |
| `CreatesMatchingTest` | test name derived from the application path | derived from the module's `sourcePath()` |
| `make:view` | `base_path()` based view path; `getTestPath()` and `testClassFullyQualifiedName()` hardcode `tests/Feature/View` and `Tests\Feature\View` | module `resources/views`; the test goes to the module's `tests/Feature/View` under `<module>Tests\Feature\View` and references `blog::…` |
| `make:component`, `make:mail`, `make:notification` | views written through `viewPath()`; `getView()` builds both the file path and the name in the class | written to the module and referenced as `blog::…`. The prefix is added where the class references the view, not in `getView()` |
| `make:config` | `config_path()` | the module's `config` directory |
| `make:command` | default command name `app:<name>` | `blog:<name>` |
| `make:provider` | appends to `bootstrap/providers.php` | adds the class to the module's `extra.hypervel.providers` and calls `module:sync` |
| `saloon` `MakeCommand` | path from `saloon.integrations_path`; namespace derived from that path relative to `$this->hypervel->path()` | the configured path relative to the application directory, applied to the module's `sourcePath()` with the matching namespace. `Http/Integrations` when the configured path is outside the application directory |
| `mcp` `MakeSkillCommand` | writes `SKILL.md` to `resource_path('skills/…')`; the generated class returns the relative path `skills/<name>`, which `Skill::directory()` resolves with `resource_path()` | writes to the module's `resources/skills`. `Skill::directory()` resolves a relative path under the owning module's `resources` directory when the skill class belongs to a module, so the generated class is unchanged and keeps working after extraction |
| `mcp` `MakeAppResourceCommand` | writes view through `viewPath()` and references `'mcp.' . $viewName` | written to the module and referenced as `blog::mcp.…` |

The other generators (in `foundation`, `routing`, `ai`, `data`, `doctor`, `mcp`, `pennant`, `inertia`) build everything from `rootNamespace()` / `getPath()` and need no change beyond the base class. Confirm each with one test.

### 9. `make:module`, `module:sync`, `module:remove`, `module:list` and `route:list --module`

Why: creating, syncing and removing a module must each be one Artisan command, so nobody has to work out which Composer command a situation needs, and there must be one place to see what is installed, enabled and out of date.

How, in `src/foundation/src/Console`:

- `make:module {name}`. The name is accepted in any case (`OrderManagement`, `order-management`) and becomes a kebab-case directory and package name and a StudlyCase namespace. Names that are not a valid package or namespace segment are rejected.
  1. Fail when the module or its directory exists. Fail too when the application leaves every package out of discovery (`*` in `dont-discover`), with a message that says modules are found through package discovery. Without it the module is created and installed but can never load. `module:sync` fails the same way, for a module directory that was copied in.
  2. Write the module tree to `<modules.path>/<name>`: `composer.json` from `module.composer.stub` (filled from `modules.vendor` / `modules.namespace`), `src/Providers/<Name>ServiceProvider.php` from the existing `provider.stub`, `routes/web.php` from `module.routes.stub`, `database/seeders/DatabaseSeeder.php` from the existing `seeder.stub`, and `.gitkeep` files for `src/Models`, `database/factories`, `database/migrations`, `tests/Feature`, `tests/Unit` (`src/Models` so `make:model --module` places models there from the start, and PSR-4 directories must exist for the optimized autoloader). Each stub is looked up in the application's `stubs` directory first, as generators do.
  3. Call `module:sync`, which installs the new directory.
- Add `module.composer.stub` and `module.routes.stub` to `stub:publish` so a team can change the template. The names are flat because `stub:publish` creates no subdirectories.
- `module:sync` makes Composer match the modules directory. It is the one command to run after editing a module's `composer.json` or copying a module directory in.
  1. Read `PackageManifest::uninstalledModules()` and `outdatedModules()`. Report that everything is in sync and stop when both are empty.
  2. Add the path repository to the root `composer.json` when missing (`Composer::modify()`), whether `repositories` is a list or keyed by name.
  3. Run one `composer require <package>:* …` for all of them (`Composer::requirePackages()`). For a new directory this adds the root entry and the link. For an outdated module, which the root already requires, it refreshes the installed metadata and installs requirements the module gained. Composer then dumps the autoloader and rebuilds the manifest. One run also means `package:discover` never sees a half-synced state.
  4. Return a failure exit code when Composer fails; its output is passed through.
  5. Call `PackageManifest::build()` on the container's manifest. Composer rebuilt the cached file in its own process, and the running process still holds the previous manifest; `doctor` checks again in the same process after this command fixed a finding (step 11).
  6. List what was installed and updated.
- `module:remove {name} {--force}` deletes a local module.
  1. Fail when the module is unknown, not local, or its resolved directory is outside the application's base path (for example a symlinked module directory or an external path repository). A vendor-installed or external module is removed with `composer remove`.
  2. Fail, naming them, when other modules list it in `requires` or `devRequires`. Composer only keeps a module that another module's `require` needs; it ignores `require-dev` of anything but the root.
  3. Ask for confirmation unless `--force` is given, saying that the directory is deleted and the module's database tables are left alone.
  4. Run `Composer::removePackages()`, and stop when it fails. Composer goes first because it cannot uninstall a package cleanly once its directory is gone. Its output is collected and printed only on failure: the `package:discover` run inside it still sees the directory and would warn that the module is not installed, a moment before step 5 deletes it.
  5. Delete the module directory, failing with an error naming the path if `deleteDirectory()` returns false.
- `module:list` (`--json`), in load order: name, package, version, path, requires, status (`enabled`, `disabled`, or `not installed` for each entry of `PackageManifest::uninstalledModules()`), whether the module is local (in JSON as a `local` boolean, `true` for uninstalled directories, so a CI matrix can select local modules without inspecting `path`), and whether the module is outdated (`PackageManifest::outdatedModules()` — shown next to status in the table, e.g. `enabled, outdated`, and as a separate `outdated` boolean in JSON so CI filters on `status == "enabled"` do not drop outdated modules). When any module is outdated or not installed, a closing line says to run `php artisan module:sync`. When `ModuleRegistry::unknownDisabled()` is not empty, a closing warning names those entries. The JSON output stays the list of modules, so a CI matrix built from it is unaffected.
- `package:discover`: after building the manifest, print a warning for each module in its `outdatedModules()` and `uninstalledModules()`, pointing at `php artisan module:sync`. A stale or uninstalled module would otherwise fail silently (a provider added to `extra` that never loads, a copied module directory that does nothing). Then create a `ModuleRegistry` from the rebuilt manifest (the container's registry was built from the previous one) and print a warning naming its `unknownDisabled()` entries. This command always runs in a process whose class loader matches the installed packages, so the registry can be built here.
- `route:list --module=blog`: match the route's `_module` action attribute when present, otherwise fall back to checking whether the route's controller or closure file belongs to the module (`routeFilePath()`, shared with `isVendorRoute()`).

### 10. `test --module`

Why: running one module's tests is the most common module-scoped task. Running them with every unrelated module switched off also proves the module's declared dependencies are complete at runtime, which catches coupling static analysis cannot see (container keys, config, route names). This is the idea behind Spring Modulith's module tests.

How, in `src/testing/src/Console`:

- `test --module=blog` (`-M blog`) appends the module's `tests` directory as the path argument. It takes one module, because ParaTest accepts one path. `--filter` narrows the run to one test.
- `--without-unrelated-modules` (only valid with `--module`) sets `MODULES_DISABLED` in the test process environment to every module except the selected one, the modules in its `requires` and `devRequires`, and everything those require (`ModuleRegistry::dependenciesOf()`). The whole run uses one module set, so the per-process test caches stay valid.
- `--without-unrelated-modules` fails when configuration, routes or events are cached. The test process would read the cached state, ignore `MODULES_DISABLED` for those layers and run with unrelated modules' config, routes or listeners still active while reporting a pass.
- `TestCommand` (application) defines the two options and adds the path and the environment value. `TestCommandBase::run()` wraps `ArgvInput` in a `TolerantArgvInput` subclass whose `parseToken()` skips unrecognized PHPUnit options and extra arguments instead of stopping option parsing at the first one, adds `--module` and `-M` to the value options and `--without-unrelated-modules` to the exact options that `filterForwardedArguments()` strips for both PHPUnit and ParaTest, and extends its attached-shortcut handling (`-cfile`) to `-M`. Testbench's `package:test` does not get the options.
- CI runs one such job per module; the docs show the matrix built from `module:list --json`.

### 11. Tinker, watcher, Inertia, Wayfinder, Doctor

- **Tinker**: `ClassAliasAutoloader` takes the vendor link paths of the enabled local modules (`vendor/<package>`) from `TinkerCommand` and treats classes mapped under them as application classes, so `Post` aliases to `Modules\Blog\Models\Post` and `tinker.dont_alias` still applies. Adding module namespaces to the `tinker.alias` include list instead would bypass `dont_alias`. Application classes win short-name collisions whatever the namespaces are called: module classes are added after the loop and only take names no application class has. Relying on classmap order would break for a module namespace that sorts before the application's (`Acme\` before `App\`).
- **Watcher** (`src/watcher/config/watcher.php`): add `modules/*/src/**/*.php` and `modules/*/config/**/*.php` to the default watch list, matching the application entries. The drivers already skip watch targets that do not exist, so an application without a `modules` directory is unaffected.
- **Inertia** (`InertiaServiceProvider::boot()`): register each enabled module's `resources/js/pages` as a namespace on the `inertia.view-finder`, so `Inertia::render('blog::posts/index')` passes `ensure_pages_exist` and the testing assertions. The client-side page resolver is application code; the docs show the resolver for module pages.
- **Wayfinder**: `GenerateCommand` has no application-path or vendor filter, so module routes and controllers are generated like any others. Add a test with a module controller to lock that in.
- **Doctor** (`src/doctor`): a forgotten `module:sync` and a misspelled disabled name both reach CI and production unnoticed otherwise; `ComposerLockIsFresh` only compares the root `composer.json` with the lock file. Two diagnostics in a new `modules` group, registered in `DoctorServiceProvider`:
  - `ModulesAreInSync` (`Modules are in sync`): skipped when no module is installed and `PackageManifest::uninstalledModules()` is empty; fails, listing the modules, when that or `outdatedModules()` is not empty. The remediation says to run `php artisan module:sync` and commit `composer.json` and `composer.lock`. It is `Fixable` in local environments, and the fix calls `module:sync`. The check reads the container's `PackageManifest`, which `module:sync` rebuilds, so the check that runs again after the fix sees the result.
  - `DisabledModulesAreInstalled` (`Disabled modules are installed`): skipped when no name is disabled; warns, listing them, when `ModuleRegistry::unknownDisabled()` is not empty. A warning and not a failure, because a name stays listed on purpose while a module's removal is rolled out.
  - `ConfigurationFilesCanBeLoaded` also loads the top-level `config/*.php` files of each enabled local module, named by their path relative to the base path, and is skipped only when there is no file at all. With cached configuration a broken module config file is otherwise missed, while the application's own files are checked. Vendor-installed modules are left out, as every other package's config is.

### 12. PHPStan

Why: Composer and conventions make modules load; only static analysis can keep them separate. These rules are the modules equivalent of Spring Modulith's verification, Packwerk and Nx's boundary lint, using metadata that already exists (`require`, `@api`, `@internal`, migrations).

How, in `src/phpstan`. All four checks are on by default, each with its own parameter and identifier:

| Parameter | Identifier | Reports |
|---|---|---|
| `checkModuleDependencies` | `hypervel.module.undeclaredDependency` | Code in module A uses a class of module B, and A does not list B in `require`. Files under A's `tests/` may also use modules from `require-dev`. Only direct requirements count. |
| `checkModuleInternals` | `hypervel.module.internalAccess` | Code outside module B (another module or the application) uses a class of B that is not public. A class is public when it is marked `@api`, or sits in one of the `modulePublicNamespaces` directly under the module's root namespace (default `Contracts`, `Data`, `Database\Seeders`, `Enums`, `Events`, `Exceptions`, `Facades`). `@internal` on the class makes it private regardless. Test files are not checked. |
| `noAppDependenciesInModules` | `hypervel.module.appDependency` | Module code uses a class in the application namespace that is not listed in `moduleAllowedAppClasses` (default empty; the skeleton lists `App\Models\User`, step 13). Modules that depend on the application cannot be extracted and create cycles; shared code belongs in a module. Test files are not checked. |
| `checkModuleTables` | `hypervel.module.tableAccess` | A query-builder call names, as a literal, a table created by the migrations of a module other than the one the code is in. Test files are not checked. |

The identifiers share the `hypervel.module.` segment, as the console and cancellation diagnostics share theirs.

Shared pieces:

- **Analysis treats every installed module as present, enabled or not.** A module's source is analysed even where the module is disabled (a development-only module in CI, for example), so its files have to be known there too, or its own models, views and translations are reported as missing in that environment only. After `bootstrap.php` boots the application and before `RuntimeInputs::captureBoot()`, it calls `ModulesServiceProvider::registerResources()` for each installed module that is not enabled. The provider is looked up with `getProvider()`; an application that removed it from its providers has no module wiring to extend. The migrator, view finder and translator then know every module, and `MigrationHelper`, `ViewFileHelper` and the translation rule need no module handling of their own for this. Config comes from the files of every installed module (`ConfigSourceResolver` below). Nothing else of a disabled module is loaded: no providers, routes or commands.
- A `ModuleMap` service (`src/phpstan/src/Support`) wraps the booted application's `ModuleRegistry`: the module of an analysed file (`forPath()` on the real path), the module of a used class (`forClass()`), and whether a file is a test file (under a module's `tests` directory or the application's `tests` path). It uses `all()`, not `enabled()`, for the same reason.
- Error messages name both modules. Tips say how to fix it: require the module in `composer.json` (and run `php artisan module:sync`, since the rules read installed metadata), mark the class `@api`, move it to a public namespace, or depend on a contract or event instead.
- Known limits, stated in the docs: coupling through config keys, route names, view names and container string keys is not checked.

Class-name checks (the first three rows):

- Three `RestrictedClassNameUsageExtension` classes in `src/phpstan/src/Rules/Modules`, one per diagnostic, because the extension point returns one result per call and two of these can apply to the same use. Each is registered with `#[Conditional(attribute: new AutowiredService, if: '%parameter%')]`.
- Each calls `RuntimeInputs::track($scope)` when the analysed file or the used class belongs to a module, so the file is analysed again when installed metadata changes.

Table check (`ModuleTableAccessRule`):

- Table ownership: `SchemaTable` gets the path of the migration file whose `Schema::create()` created it. `MigrationHelper::aggregate()` hands each file's path to `SchemaAggregator::addStatements()`; renames keep it, and tables that come from a schema dump have none. Bump `MigrationCache::CACHE_FORMAT_VERSION`.
- The rule looks at `table()`, `from()`, `join()`, `joinWhere()`, `leftJoin()`, `leftJoinWhere()`, `rightJoin()`, `rightJoinWhere()`, `crossJoin()`, `straightJoin()` and `straightJoinWhere()` on a query builder, Eloquent builder, relation, connection or the `DB` facade, with a literal first argument. An `as` alias is stripped; names with a schema or database qualifier, expressions and subqueries are skipped.
- The name is looked up the way a model's table is: on each configured connection, `ConnectionConfig::physicalTable()` then `SchemaConnection::findTableKey()`, so prefixes, schemas and case rules apply. `ModelPropertyHelper` owns the loaded schema and gets one public method for this lookup.
- It reports when every table found that way was created by a migration of one module, and the analysed file is outside that module. The fix is to go through the owning module's public models or API.
- `ModelPropertyHelper::trackSchemaDependency()` accepts a scope as well as a class, as `RuntimeInputs::track()` does, and the rule calls it, so the file is analysed again when migrations change.
- Known limits, stated in the docs: raw SQL, table names built at runtime, and tables that only exist in a schema dump are not checked.

Existing services:

- `ConfigSourceResolver`: skip `ModulesServiceProvider` in `discoverProvider()`. Its `mergeConfigFrom()` calls sit in a loop with no constant arguments, so parsing it would set `unknownWrites` and turn off config typing in every application. Add each installed module's `config/*.php` as a definite merge instead (key from the file name, no mergeable options), and each module `config` directory as a package config directory, so `config('blog.…')` is typed and `env()` is allowed in module config files. This covers disabled modules too, whose config the runtime does not merge.
- `RuntimeInputs`: add each module's `config` directory to the tracked config directories, and each module's convention files and directories (step 4 and step 5) to the paths whose presence is tracked, because the booted application depends on whether they exist.
- `ViewFileHelper`: when no `viewDirectories` are configured, treat each local module's `resources/views` directory as a named directory whose views are named `<module>::<view>`, and include it in the root view files. Then the unused-view rule reports unused module views and the missing-translation rule scans module views. Package view namespaces stay scan-only.
- Audit `src/phpstan` for checks that decide "vendor vs application" from a path. PHPStan can see a module class through its `vendor/…` symlink path; normalize with `realpath` wherever that changes a result.
- Add the parameters to `extension.neon` and its schema.

### 13. Skeleton (`skeletons/hypervel`)

Why: a new application should be module-ready with no setup.

- `composer.json`: add the `modules/*` path repository.
- `modules/.gitkeep`.
- `phpunit.xml`: add a `Modules` test suite for `modules/*/tests` and `modules/*/src` to `<source>`. PHPUnit expands wildcards in both places (both go through `php-file-iterator`). Check that a fresh application with no modules still passes `composer test` without warnings.
- `phpstan.neon`: add `modules` to `paths`, and `moduleAllowedAppClasses: [App\Models\User]`. The skeleton ships that model and `make:policy --module` imports it, so a new application passes analysis as generated; a team that moves its user model into a module deletes the line.
- `vite.config.js`: add `modules/*/resources/views/**`, `modules/*/src/View/Components/**`, `modules/*/lang/**` and `modules/*/routes/**` to `refresh`.
- `resources/css/app.css`: add `@source` lines for `modules/*/resources/**/*.blade.php` and `modules/*/resources/**/*.js`.

`make:module` adds the path repository to an existing application. The PHPUnit, PHPStan, Vite and CSS entries are documented as one-time setup for applications created before this change.

### 14. Testbench

Why: after extraction a module is the root package of its own test suite, so it is not in `installed.json` and none of its conventions would load in its own tests.

How: when Testbench adds the package under test to the manifest (`rootManifest`) and the root `composer.json` has type `hypervel-module`, build its `module` entry with the static method from step 1, passing the package root as an absolute `install_path` (which `ModuleRegistry` and `PackageManifest::outdatedModules()` both accept). In `CreatesApplication::resolveDefaultApplication()`, register `EventServiceProvider` in a `booting` callback when at least one module is enabled, so module listeners are discovered without changing upstream Testbench behavior for non-module packages.

With that (and package discovery enabled via `$enablesPackageDiscoveries = true` or `WithWorkbench`, matching standard Testbench usage), the extracted module's config, views, migrations, commands and listeners load in its own tests, its routes load because Testbench registers a route provider (step 5), and `hypervel/phpstan` in package mode sees it as a module, so the boundary rules keep checking it.

### 15. Testing plan

Rules for all of it: run each test file as soon as it is written or changed (`./vendor/bin/phpunit --no-progress <file>`, with `-c phpunit.phpstan.xml.dist` for `tests/PHPStan`). Paths not marked new exist today and are extended. Rows without a path name a test to find next to the class's existing tests, or add there.

**Fixtures**

- Three fixture modules in `tests/Foundation/Fixtures/modules/`, shared by the tests of every package, with their namespaces (`Hypervel\Tests\Foundation\Fixtures\Modules\<Name>\`) mapped in the root `composer.json` `autoload-dev` the way `Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk\` is. `tests/` is never shipped and is excluded from the main analysis:
  - `blog`: the full layout (provider, config, all four route files, views with an anonymous and a class component, PHP and JSON translations, a migration, model, factory, seeder, event, listener, command, form request, policy, Inertia page).
  - `billing`: requires `blog`; two providers; one class in `Contracts`, one marked `@api`, one `@internal` class inside `Events`, one plain internal class; a migration creating its own table.
  - `reports`: requires nothing and nothing requires it, so a test can disable it on its own; a provider, a route file, a command, a config file, a model with a migration, a view and a translation.
- `tests/Foundation/Fixtures/ModuleFixtures.php` builds a `ModuleRegistry` of the fixtures from each one's `composer.json` with the step 1 extraction method, optionally with some disabled or marked as installed from a package repository. A test that only needs the registry binds it (`$app->instance(ModuleRegistry::class, ModuleFixtures::registry())`); this works in unit tests with a hand-built container too.
- `tests/Foundation/Modules/Concerns/UsesFixtureModules.php` is for tests that need the modules wired at boot: it overrides `resolveApplication()` and replaces the `ModuleRegistry` singleton before bootstrapping.
- Tests that write files (generators, `make:module`, `outdatedModules()`) use a module in a `ParallelTesting::tempDir()` directory, never the committed fixtures. `tests/Foundation/Modules/Concerns/CreatesTemporaryModules.php` creates one and installs it into the application.
- Registry unit tests use plain arrays and temp directories and extend `Hypervel\Tests\TestCase`.

**Manifest and registry**

| File | Covers |
|---|---|
| `tests/Foundation/FoundationPackageManifestTest.php` | module record fields (name, install path, namespaces, `requires`, `dev_requires`, `local`); the checksum ignores how requirement names are written and changes with each hashed field; `modules()`; `providers()` still lists module providers; duplicate module names throw naming both packages, unless one of them is not discovered; a module without a PSR-4 namespace throws naming the package; `dont-discover` applies; `extra.hypervel.module` supplied by a package is overwritten; `outdatedModules()`; `uninstalledModules()`, which ignores a directory of another package type and an installed package that is not discovered |
| `tests/Support/Modules/ModuleTest.php` (new) | root namespace is the shortest prefix, the first declared on a tie; `sourcePath()` is the first directory of a prefix with several; `classFromFile()` for each PSR-4 entry and for a file outside the module |
| `tests/Support/Modules/ModuleRegistryTest.php` (new) | paths through a symlinked install path; load order (requirement first, then the highest provider `$priority` whatever the order of the provider list, with a negative value sorting after a module that has no providers, then name); two-module and three-module cycles throw naming the modules; packages that are not modules are dropped from `requires`; disabled names; an enabled module requiring a disabled one throws naming both, while a disabled module requiring a disabled one and an enabled module that lists a disabled one only in `devRequires` do not; `dependenciesOf()` through several levels; `forClass()` longest prefix, including a second prefix outside the root namespace; `forPath()`; `unknownDisabled()` compares names exactly and lists each once; a missing module directory throws naming the module, the path and both fixes |

**Loading**

| File | Covers |
|---|---|
| `tests/Foundation/Modules/ModuleProviderRegistrationTest.php` (new) | tier order framework → package → module → application, with module providers absent from the packages tier; register and boot order follow requirements; a module's providers register by `$priority`; a disabled module registers nothing; a provider whose `isEnabled()` is false is skipped while its module stays enabled and wired; a module provider also listed in `app.providers` registers once; module without providers |
| `tests/Foundation/Modules/ModulesServiceProviderTest.php` (new) | config merged and overridable by the application; not merged for a disabled module, whose config file name another module may then use; available inside a package provider's `register()`; duplicate config file names throw; nothing merged when config is cached; view, vendor override, anonymous component and class component render; PHP and JSON translations; migration paths registered with the migrator (a test process migrates once, so running `migrate` here would depend on test order); class command, discovered through its module's class name, and `routes/console.php` command registered; schedule entry present; channels file loaded; none of it for a disabled module |
| `tests/Foundation/Modules/ModuleRoutesTest.php` (new) | `web` and `api` groups; default and custom API prefix; a module route wins over an application catch-all; a route pattern registered by a provider applies; disabled module has no routes; route files are not loaded on top of cached routes |
| `tests/Foundation/FoundationApplicationBuilderTest.php` | `withRouting(apiPrefix:)` sets the static prefix |
| `tests/Foundation/Support/Providers/RouteServiceProviderTest.php` | `flushState()` resets the prefix |
| `tests/Foundation/Support/Providers/EventServiceProviderTest.php` | module listener discovered with the right class name; still discovered with custom discovery paths; not discovered when discovery is off or the module is disabled; regression test: `addEventDiscoveryPaths()` with nothing configured keeps `app/Listeners`. `event:cache` calls the same `discoverEvents()` and needs no test of its own |
| `tests/Foundation/FoundationFormRequestModelTest.php` | model guessed in the request's module before the application |
| `tests/Auth/GatePolicyResolutionTest.php` | a module model's policy inside its module is guessed; a module model without one does not get a same-named class from above its module; `guessPolicyNamesUsing()` still wins; unchanged result when no registry is bound |

**Database**

| File | Covers |
|---|---|
| `tests/Database/DatabaseEloquentFactoryTest.php` | model → factory inside a module, including a nested model namespace; factory → model inside a module; `guessFactoryNamesUsing()` and `guessModelNamesUsing()` still win. The existing tests run with no registry bound and cover `$model` and `#[UseModel]`, which return before any guessing |
| `tests/Database/PruneCommandTest.php` | module models pruned without `--path`, also when the application has no `Models` directory; `--path` behaves as before |
| `tests/Database/SeedCommandTest.php` | `--module` default seeder, with the same progress output as the application's root seeder; relative and absolute `--class`; a vendor-installed module is accepted |
| `tests/Database/DatabaseMigrationMakeCommandTest.php` and one `*:table` generator test | `--module` writes to the module's `database/migrations`; the `*:table` already-exists check looks in the module |

**Console**

| File | Covers |
|---|---|
| `tests/Console/GeneratorCommandModuleTest.php` (new) | namespace and path under the module; `-M`; unknown module and vendor-installed module errors; `--target-path` / `--target-namespace` win; `--module` forwarded through `call()` and `callSilently()`, not forwarded to a command without the option, not overwritten when the nested call passes its own |
| the generator's test in `tests/Integration/Generators/` (new where a command has none) | one module case per row of the step 8 table, asserting the file path, namespace and the row's specific output |
| one data-provider test (new, `tests/Integration/Generators/`) | every other generator writes under the module with the module namespace |
| `tests/Integration/Generators/ProviderMakeCommandTest.php` | module `composer.json` gains the provider and `module:sync` is called |
| `MakeModuleCommandTest` (new) | name normalization and rejected names; file tree and `composer.json` content with custom `vendor` / `namespace`; a custom stub in the application's `stubs` directory is used; `module:sync` called; existing module fails |
| `ModuleSyncCommandTest` (new) | path repository added once, for list and keyed `repositories`; uninstalled directories and outdated modules required together in one Composer call; nothing to do; failure exit code when Composer fails (fake); the container's manifest is rebuilt after a successful run |
| `ModuleRemoveCommandTest` (new) | unknown module, vendor-installed module and a module another module lists in `require` or `require-dev` are refused; confirmation and `--force`; Composer runs before the directory is deleted (fake); Composer's output is hidden on success and printed on failure; the directory is kept when Composer fails |
| `ModuleListCommandTest` (new) | table and `--json`; every status and `outdated` flag; unknown disabled names are named in the table output and absent from the JSON |
| `package:discover` test | outdated, uninstalled and unknown disabled name warnings, read from the rebuilt manifest and not from the one the command booted with; silent when there is nothing to report |
| `tests/Integration/Foundation/Console/StubPublishCommandTest.php` | the two module stubs published |
| `tests/Foundation/Console/RouteListCommandTest.php` | `--module` for controller and closure routes |
| `tests/Testing/Console/TestCommandTest.php` | module path appended for PHPUnit and ParaTest; `--module=blog`, `-M blog` and `-Mblog` stripped from forwarded arguments; `--without-unrelated-modules` environment value covers `requires`, `devRequires` and their requirements; `--without-unrelated-modules` without `--module` fails; `--without-unrelated-modules` with cached configuration fails; a vendor-installed module fails |

**Other packages**

| File | Covers |
|---|---|
| `tests/Tinker/ClassAliasAutoloaderTest.php` | class under a local module link is aliased; `dont_alias` applies to it; other vendor classes stay excluded; an application class wins a short-name collision, also against a module namespace that sorts before it |
| `tests/Inertia/InertiaServiceProviderTest.php` | module page passes `ensure_pages_exist`; a disabled module's pages are not registered |
| `tests/Wayfinder/GenerateCommandTest.php` | a module controller and route are generated |
| `tests/Mcp/Feature/Server/SkillsTest.php`, `tests/Mcp/Feature/Console/MakeSkillCommandTest.php` | `Skill::directory()` for a module skill class; the skill command's `--module` output |
| Saloon make command test (new, `tests/Saloon/Console/`) | `--module` target path and namespace |
| `ModulesAreInSync` and `DisabledModulesAreInstalled` tests (new, next to the existing diagnostic tests) | each result; the sync fix calls `module:sync` and reports a failed run; the sync fix is offered in local environments only |
| the existing `ConfigurationFilesCanBeLoaded` test | a broken config file of an enabled local module fails, named by its path; disabled and vendor-installed modules are not loaded; an application without a config directory is still checked when a module has config files |

No watcher test: the change is two default config entries, and a test would only restate them.

**PHPStan** (`tests/PHPStan`, following the existing rule, type and result-cache test structure; the analyzer test application loads the fixture modules through its bootstrap)

| Test | Covers |
|---|---|
| one rule test per class-name diagnostic | passing and failing fixtures for: `new`, static call, type declaration, `extends`, attribute and PHPDoc uses; direct vs indirect requirement; `require-dev` in a test file; public namespace, `@api`, `@internal` inside a public namespace, nested public namespace; application code using a module internal; `moduleAllowedAppClasses`; test files skipped; each parameter set to false |
| `ModuleTableAccessRule` test | each method; alias stripped; qualified names, expressions and dump-only tables skipped; own table allowed; application table allowed; a table on a connection with a prefix is matched; parameter false |
| disabled-module analysis test | with one fixture module disabled in the analysed application: its model columns, its namespaced views and its namespaced translations resolve; boundary diagnostics involving it are still reported; its providers, routes and commands are not loaded |
| schema aggregator test | creating migration recorded, kept through a rename |
| `ConfigCompositionTest.php` | module config key typed, also for a disabled module; application override typed; `unknownWrites` stays false with `ModulesServiceProvider` loaded; `env()` allowed in a module config file and still reported in module source |
| `tests/PHPStan/Rules/UnusedViewsRuleTest.php`, `NoMissingTranslationsRuleTest.php` | unused module view reported as `blog::…`; used one not reported; missing translation in a module view reported |
| `RuntimeInputsDependencyTest.php` | a file with a boundary result is analysed again after installed metadata changes; a config read is analysed again after a module config file is added; adding a module route file changes the key |
| model property test | columns from a module migration are known |

**End to end**

- New `dogfood/modules`: a small application with two local modules (one requiring the other) installed through the `modules/*` path repository, plus a `phpunit.xml` and `phpstan.neon` copied from the updated skeleton. Its tests assert, against a real Composer install, that the modules boot in order, their routes, config, views and migrations work, a module route still responds after `route:cache` (the cache is built in a subprocess, which only a real install can give modules), `test --module=<name> --without-unrelated-modules` passes, `module:sync` installs a module directory copied in and picks up a requirement added to a module's `composer.json`, `module:remove` uninstalls and deletes a module, and PHPStan reports a planted violation of each of the four diagnostics and nothing else. Add it to `composer test:dogfood`. This is the only place the Composer symlink, the manifest build, the PHPUnit globs and PHPStan's view of symlinked paths are exercised for real.
- Testbench package mode: a `hypervel-module` root package fixture under `tests/Testbench`, run by `composer test:testbench`, asserting its conventions and routes load.
- Skeleton: in a throwaway copy with an empty `modules` directory, `composer test`, `composer analyse` and a parallel test run exit 0 with no warnings; then the same after `make:module`.

**Verification order at the end of each slice**: `composer analyse`, then the changed test files (`composer test:parallel -- --processes=4 <paths>` for several), `composer test:phpstan` after any `src/phpstan` change, `composer test:testbench` after any Testbench change, `composer check:skeleton-config` after the config file is added, and `composer test:dogfood` once step 13 is done. `composer lint:fix` before review.

### 16. Documentation

- New `src/docs/modules.md` in Laravel-docs prose: creating a module, the layout and what each path does, providers, dependencies between modules and load order, disabling (the config list, that a provider's `isEnabled()` skips only that provider, and that `module:list` and `doctor` report a listed name that matches no installed module), generators and `--module`, testing (including runs without unrelated modules and the CI matrix), frontend pages (with the Inertia resolver example), boundaries and static analysis, running `module:sync` after editing a module's `composer.json` or copying a module in (and running Composer directly — `composer update <package>` or `composer remove` — when a metadata error such as a requirement cycle stops Artisan from booting), removing a module (its tables stay; roll them back or drop them first), deployment (the `modules` directory must exist before `composer install` runs, which matters for Dockerfiles that install dependencies before copying the application), extracting to a package.
- `documentation.md` (navigation), `structure.md` (the `modules` directory), `artisan.md` or the relevant generator pages (`--module`), `testing.md` (module suite, `test --module`), `static-analysis.md` (the four diagnostics with their fixes, limits and valid reasons to ignore, the two list parameters, and that analysis covers every installed module whether or not it is enabled where it runs), `watcher.md` (default paths), `doctor.md` (the two module diagnostics under Default Diagnostics, and module config files in the config file check), `packages.md` (the `hypervel-module` type and the modules provider tier), `providers.md` (the provider priority section, which says priority only applies to discovered package providers; and the `isEnabled` section, for what it does in a module; its example reads `modules.riak.enabled`, which now sits under the `modules` config file, so change the key to `riak.enabled`), `routing.md` or `packages.md` where `beforeLoadingRoutes()` is described (the API prefix getter).
- `porting-from-laravel.md`: one entry for applications using `nwidart/laravel-modules` or `internachi/modular`, pointing at `modules.md`.
- Package READMEs, `Differences From Laravel`: `foundation` (modules provider tier; module listener discovery alongside custom discovery paths; `addEventDiscoveryPaths()` keeps the default path), `database` (factory and model name guessing inside modules), `auth` (policy guessing for a module class stays inside its module), `console` (`--module` on every generator).

### 17. Consumer check

After the framework change, search `packages/hypervel/`, `packages/hypervel-dev/` and `apps/` in the monorepo, and other packages in components, for: `GeneratorCommand` subclasses that define a `module` option or an `-M` shortcut, or override `rootNamespace()`, `getPath()`, `qualifyModel()`, `viewPath()` or `runCommand()`; overrides of `Application::discoverProviders()` and `Gate::guessPolicyName()`; overrides of `DiscoverEvents::classFromFile()`, `Kernel::commandClassFromFile()` and `EventServiceProvider::discoverEventsWithin()`; callers of `addEventDiscoveryPaths()`; subclasses of `TestCommandBase` and `ClassAliasAutoloader`; `Skill` subclasses that override `directory()`; and `DefaultProviders` customizations.

## Owner approvals

All approved:

- **The four PHPStan diagnostics** in step 12, all on by default, each with its own off switch.
- **Git workflow.** After the peer code review of a checkpoint passes, commit on `feature/modules` and push it to `origin` (a normal push, never forced). Checkpoints: steps 1–7 (core loading), steps 8–11 (commands and generators), step 12 (PHPStan), steps 13–16 (skeleton, Testbench, end-to-end tests, documentation).
- **Modules are built in and always on:** `ModulesServiceProvider` in `DefaultProviders`, the `ModuleRegistry` base binding, and the skeleton changes in step 13.
- **Names:** `make:module`, `module:sync`, `module:remove`, `module:list`, `--module` / `-M` (generators, `db:seed`, `route:list`, `test`), `test --without-unrelated-modules`, the `modules` config file with `MODULES_DISABLED`, the `Modules` facade, and the `hypervel-module` Composer type.
- **Module behavior:**
   - A modules provider tier between packages and the application, ordered by module requirements.
   - `modules.disabled` is the only module switch. A provider's `isEnabled()` skips that provider only.
   - Default factory and model name guessing for classes inside a module. Laravel maps these to names that cannot exist, so no working code changes.
   - Policy guessing for a module class only considers policies in the same module. Laravel's guessing would also try one namespace above the module.
   - Every generator gains `--module` / `-M`.
   - Module listener directories are discovered even when the application passes custom paths to `withEvents(discover: …)`.
- **Changes to existing behavior:**
   - `EventServiceProvider::addEventDiscoveryPaths()` adds to the default path instead of replacing it. This is a bug fix for behavior Hypervel shares with Laravel; nothing in the framework calls the method.
   - `make:controller` builds the form request namespace from the root namespace instead of the literal `App\Http\Requests`.
