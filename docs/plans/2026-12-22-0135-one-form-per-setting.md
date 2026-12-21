# One form per setting

Remove the Laravel attributes that duplicate a property Hypervel's base classes already own, and the static or undeclared properties that duplicate a kept attribute. Each setting ends with one declarative form, plus a method override where a dynamic value is needed.

## Contract

- No setting keeps two equivalent declarative forms. Nothing is kept for compatibility with earlier Hypervel revisions.
- Each removed form is rejected with a `LogicException` that names the replacement. PHP never loads an attribute nobody asks for, so without the check a removed attribute would be ignored silently.
- Removed attribute classes are deleted (four move to Data). Checks compare `ReflectionAttribute::getName()` against string names and never instantiate.
- The only new application-facing API is `ConditionallyLoadsAttributes::$preserveKeys`. No shared rejection helper, no new PHPStan rule, no new caches beyond the ones named below.
- The PR body carries the Scope tables below, reasons included, so each removal is justified by what goes wrong and not by duplication alone.

### The rule

Compare real behavior first (inheritance, per-instance overrides). Two forms are duplicates only when one covers everything the other does.

1. The base class declares a typed instance property for the setting: the property is the only form.
2. The setting is a per-class link to another class or marks a method's role: the attribute is the only form.
3. A static or undeclared property duplicates a kept attribute: the property goes.
4. Both forms stay when neither covers the other (queue settings, below).

### Why, in general

- PHP does not inherit class attributes. Each attribute hand-rolls its own walk, and they disagree: `resolveClassAttribute()` covers parents and traits, `resolveCollectionFromAttribute()` parents only, and `Collects`, `PreserveKeys`, `UseModel`, `UseFactory` and the console attributes the class only. A property is inherited and overridden by PHP itself.
- PHP does not require an attribute's class to exist or to fit where it is declared, and never loads it unless something asks for that exact name. A wrong import is silent. With `Hypervel\Console\Attributes\Hidden` on a model, the password is serialized and nothing throws; with the queue `Connection` on a model, the connection is ignored. Both were reproduced. Property syntax has no import to get wrong, and a wrongly typed property is a PHP error. The rejection checks in this plan match the removed names only; they do not detect wrong imports of other live attributes.
- Where both forms exist, the rules that merge them are code we own (`Model::classAttributeOverridesProperty()`, `GuardsAttributes::guardConfiguration()`, `FormRequest::nearestClassWithAttribute()`), and Laravel has shipped fixes in the same area (`laravel/framework` #59404 for trait initializers colliding with attribute parsing, #60952 for `Guarded` on pivots).
- Doctrine and Tempest map a table with an attribute because their entities are plain classes with no property behind the setting. An Eloquent model has one.

### Scope

**Attributes removed, property kept (21 classes deleted, 4 moved, and Symfony's `AsCommand` rejected on Hypervel commands):**

| Owner | Attribute → property | What goes wrong with the attribute |
|---|---|---|
| Model | `Table` → `$table`, `$primaryKey`, `$keyType`, `$incrementing`, `$timestamps`, `$dateFormat` (`key: false` → `$primaryKey = null`) | The nearest `Table` replaces the parent's as a whole. A child adding `#[Table(timestamps: false)]` to a parent with `#[Table('ledger_entries', key: 'entry_id', keyType: 'string', incrementing: false)]` silently gets table `archived_entries`, key `id`, type `int`, incrementing on (reproduced, also on a subclass of `ActivityLog`'s `Activity`). Its `key` and `keyType` only apply while the property still holds the default, so a child cannot use it to change a parent's non-default property, and a child property set back to the default is overwritten |
| Model | `Connection` → `$connection` | A child declaring `$connection = null` to return to the default still gets the parent's attribute |
| Model | `DateFormat` → `$dateFormat` | A second attribute for a setting `Table` also carries; both lose to an inherited non-null property, so a child's attribute is ignored when a parent declares a `$dateFormat` |
| Model | `WithoutIncrementing` → `$incrementing = false`; `WithoutTimestamps` → `$timestamps = false` | Flags with no off value. An inherited one beats a child's `$incrementing = true` or `$timestamps = true`, so a subclass cannot turn the setting back on. The framework's own ClickHouse base model avoids the attribute for this reason |
| Model | `Fillable`, `Hidden`, `Visible`, `Appends` → `$fillable`, `$hidden`, `$visible`, `$appends` | The nearest attribute is merged into the property. A child's attribute replaces a parent's attribute but adds to a parent's property, so the result depends on which form the parent used. For `Hidden` and `Fillable` a mistake exposes or mass-assigns columns |
| Model | `Guarded` → `$guarded`; `Unguarded` → `$guarded = []` | Two attributes and a property decide one list. `guardConfiguration()` exists to pick the nearest of the three across parents and traits, and cannot tell a property assigned its default from an untouched one |
| Model | `Touches`, `Refreshes` → `$touches`, `$refreshes` | Applied only when the property is empty. A child's attribute is ignored when a parent declares a nonempty property, and a child declaring `[]` to clear an inherited attribute gets it repopulated |
| Command | `Signature`, `Description`, `Help`, `Hidden`, `Aliases` → `$signature`, `$description`, `$help`, `$hidden`, `$aliases` | Read from the class only. A child command loses its parent's attribute-declared signature, aliases, help, description and hidden status, while properties are inherited (reproduced). Aliases have three sources (`Aliases`, `Signature(aliases:)`, `$aliases`) and the attribute replaces the property |
| Command | Symfony `AsCommand` on a Hypervel command → `$signature` or `$name`, `$description`, `$aliases`, `$hidden` | Lazy discovery registers the attribute's name and aliases, but a command with a signature is constructed under the signature's name. `#[AsCommand(name: 'a')]` with `$signature = 'b'` fails lookup of `a`, and aliases given only in the attribute fail even when the names match (reproduced). 245 of the 260 framework commands that carry it state their name twice |
| FormRequest | `StopOnFirstFailure`, `ErrorBag`, `RedirectTo`, `RedirectToRoute` → `$stopOnFirstFailure`, `$errorBag`, `$redirect`, `$redirectRoute` | No bug found; the reasons are design. On one class the attribute overrides the property's value, so two declarations of one setting can disagree with no error. `StopOnFirstFailure` has no off value, so a child turns it off only by switching to the property. `$redirectAction` has no attribute, so redirects already mix forms. The property is the state the request reads and PHP inherits it. URI-before-route precedence, and clearing `$redirect` to switch a child to a route, are the same with properties. The classes move to Data, where they are the only fixed form (section 5) |
| ResourceCollection | `Collects` → `$collects` | Not inherited, so a subclass of an attributed collection falls back to the naming guess. It outranks `$collects`, which is live instance state |
| Resources | `PreserveKeys` → `$preserveKeys`, now declared (section 6) | Not inherited (a child of an attributed parent reindexed key 7 to 0, reproduced) and cannot be set per instance. Its property twin was undeclared, so `collection()` built `new static([])` to read it, which fails for a resource whose constructor types its argument |
| Factory | `UseModel` → `$model` | Not inherited, and it outranks a model chosen at runtime through `useModel()` or the constructor, including the binding `#[UseFactory]` makes |

**Properties removed, attribute kept:**

| Setting | Removed → kept | What goes wrong with the property |
|---|---|---|
| Custom builder | `static $builder` → `#[UseEloquentBuilder]`, `newEloquentBuilder()` override | A parent's attribute masks a child's `static $builder`. Five framework traits each repeat "attribute, else the property unless it holds the default" to combine it with their own guarded builder |
| Custom collection | `static $collectionClass` → `#[CollectedBy]`, `newCollection()` override | A parent's attribute masks a child's `static $collectionClass` |
| Factory | `static $factory` → `#[UseFactory]`, `newFactory()` override, naming convention | Undeclared on `Model`. It is inherited and the factory builds its own target, which need not be the child (or even the parent), and it wins over the child's own `#[UseFactory]` (reproduced). `#[UseFactory]` is direct-only and binds the declaring model; an inherited or target-preserving choice is a `newFactory()` override |
| Test seeding | `$seed`, `$seeder` → `#[Seed]`, `#[Seeder]`, `shouldSeed()` and `seeder()` overrides | Undeclared, read through `property_exists`. An inherited `#[Seed]` beats a child's `$seed = false` and an inherited `#[Seeder]` beats a child's `$seeder`, so the property cannot do the one thing it is needed for. The method overrides can |

For builder, collection and factory the attribute is kept because the setting is a fixed per-class link that nothing mutates per instance, and the method override already covers dynamic choices. For the form-request and resource settings the property is kept because it is live instance state the class already owns.

**Unchanged, both forms kept:** queue settings. The properties carry per-instance values that an attribute cannot hold (tenancy and Reverb jobs take them as constructor arguments, Scout fills them from config, the mail, notification and broadcast wrappers copy them). The attributes give a class default where `Queueable` already declares `$queue`, `$connection` and `$delay`, which a job cannot redeclare with another value. `NoLegacyQueuePropertiesRule` stays.

**Unchanged:** console `Usage`, `FailOnUnknownFields`, `AsCommand` on plain Symfony commands, `Scope`, `Boot`, `Initialize`, `ObservedBy`, `ScopedBy`, `UsePolicy`, `UseFactory`, `UseResource`, `UseResourceCollection`, `RouteKey`, routing, container, Scout, testing lifecycle and Data's own attributes.

### Rejection messages

`The #[Name] attribute on [Class] is not supported in Hypervel. Declare the {owner}'s $property property instead.` and, for removed properties, `The $name property on [Class] is not supported in Hypervel. Use the #[Name] attribute or override method() instead.` `Name` is the attribute's short class name; `Class` is the class or trait that carries it.

## 1. Eloquent model settings

### Rejection check

Add to `Model` a constant map and one protected static method, called from `bootTraits()` with the `ReflectionClass` and `class_uses_recursive()` result it already builds:

```php
/**
 * The unsupported Laravel configuration attributes and the properties that replace them.
 */
protected const array UNSUPPORTED_ATTRIBUTES = [
    'Hypervel\Database\Eloquent\Attributes\Table' => '$table, $primaryKey, $keyType, $incrementing, $timestamps and $dateFormat properties',
    'Hypervel\Database\Eloquent\Attributes\Connection' => '$connection property',
    // DateFormat, WithoutIncrementing, WithoutTimestamps, Fillable, Guarded, Unguarded,
    // Hidden, Visible, Appends, Touches, Refreshes
];
```

The method walks the class, each parent below `Model`, and every trait in the `class_uses_recursive()` list, comparing each `getAttributes()` name against the map. Traits are included because `resolveClassAttribute()` and `guardConfiguration()` honor trait attributes today, so a `#[Hidden]` on a trait would otherwise stop hiding with no error. It then rejects a static `builder` or `collectionClass` property (`ReflectionClass::hasProperty()` plus `isStatic()`, which covers inherited declarations once `Model` no longer declares them; section 2). It runs once per class under the existing boot lock.

### `initializeModelAttributes()` stays as an empty hook

Strip its body and keep the method, its calls in `__construct()` and `__wakeup()`, and its entries in `CONSTRUCTION_METHODS`, `canCloneNewInstances()` and PHPStan's `NoModelMakeRule`. Reword its docblock: it runs once the trait initializers have run, before defaults and fill.

`HasPermissionPartition` overrides it to choose the tenant UUID key, and PHPStan's `ModelHelper::newInstanceWithoutConstructor()` calls it on an instance it builds without running trait initializers. Do not move that override into `initializeTraits()`: `ModelHelper` must not run arbitrary trait initializers, so stock `Role` and `Permission` under tenancy would be analyzed with an `int` incrementing key instead of `string`, which also changes the column `foreignIdFor()` infers. Keeping the hook also means an application's override keeps running instead of being skipped silently.

### Remove from `Model`

- `classAttributeOverridesProperty()`, `$classAttributeOverrides`, `classPropertyDeclarer()`, `$classPropertyDeclarers`, and their resets in `clearBootedModels()` and `flushState()`.
- The `WithoutTimestamps` and `Table` reads in `isIgnoringTouch()`; it keeps `get_class_vars($class)['timestamps']`.
- From `CONSTRUCTION_METHODS`: `resolveClassAttribute`, `classAttributeOverridesProperty`, `mergeFillable`, `guardConfiguration`, `mergeHidden`, `mergeVisible`, `mergeAppends`. `inheritsModelMethods()` reflects every listed name, so a deleted method left in the list throws. Check each remaining entry against the constructor's call graph.
- The now-unused attribute imports.

`resolveClassAttribute()` and `$classAttributes` stay for `RouteKey` and `UseEloquentBuilder`. The public merge methods (`mergeFillable()`, `mergeHidden()`, `mergeVisible()`, `mergeAppends()`) stay.

### `hasExplicitPrimaryKeySettings()`

Its `Table` half goes and it becomes one cached boolean per class, replacing the generic declarer cache:

```php
protected static function hasExplicitPrimaryKeySettings(): bool
{
    return static::$explicitPrimaryKeySettings[static::class] ??= (new ReflectionProperty(static::class, 'keyType'))->class !== self::class
        || (new ReflectionProperty(static::class, 'incrementing'))->class !== self::class;
}
```

Declare `$explicitPrimaryKeySettings` (`array<class-string<self>, bool>`) and reset it in `clearBootedModels()` and `flushState()`.

### First-initialization flag

Rename `$modelClassAttributesInitialized` to `$modelInitialized` and reword its docblock: construction initializes a fresh instance once; unserialization restores an initialized instance, so initializers must not overlay its runtime state. It is set where it is set today, after `initializeModelAttributes()`. Its readers are `initializeHasAttributes()` (keeps `casts()` from being re-merged over restored casts) and `HasPermissionPartition::initializeModelAttributes()`, which only needs the rename.

### Trait initializers

- Delete `GuardsAttributes::initializeGuardsAttributes()`, `guardConfiguration()`, `guardConfigurationFromTraits()` and `$guardConfigurations` (with its resets in `Model`).
- Delete `HidesAttributes::initializeHidesAttributes()`, `HasTimestamps::initializeHasTimestamps()`, `HasRelationships::initializeHasRelationships()`.
- `HasAttributes::initializeHasAttributes()` keeps the flag guard, the casts block and `flushCastCaches()`. The `DateFormat`, `Table` and `Appends` lines go.

`HasActivityTenancy::usesTenantUuid()` only calls `hasExplicitPrimaryKeySettings()` and needs no change.

## 2. Builders and collections

- `Model`: delete `static $builder` and `static $collectionClass` and their resets in `flushState()`. `newEloquentBuilder()` returns `new Builder($query)` when no valid attribute class resolves. `HasCollection::newCollection()` resolves `resolveCollectionFromAttribute() ?? Collection::class`.
- `clickhouse/src/Eloquent/Model.php`: `#[UseEloquentBuilder(Builder::class)]` on the class replaces the property; subclasses inherit it through the parent walk.
- `notifications/src/DatabaseNotification.php`: `#[CollectedBy(DatabaseNotificationCollection::class)]` replaces the property.
- `nested-set/src/HasNode.php`, `nested-set/.../TenantScopedNode.php`, `tenancy/src/Concerns/TenantScoped.php`, `tenancy/src/Concerns/TenantBoundCredential.php`: drop the `static::$builder` branch. When `resolveCustomBuilderClass()` returns `false`, use the trait's own default builder. Keep each `is_a()` validation and its exception, so "no selection" still picks the guarded default and an incompatible supplied builder still throws.
- `activity-log/.../HasActivityTenancy.php`: `$declaredBuilder` is the attribute result or `null`.
- The model check in section 1 rejects a declared static `builder` or `collectionClass` property, naming `#[UseEloquentBuilder]` / `newEloquentBuilder()` and `#[CollectedBy]` / `newCollection()`.

## 3. Factories

- `HasFactory::newFactory()`: a static `factory` property on the model throws (use `#[UseFactory]` or override `newFactory()`); otherwise return `getUseFactoryAttribute()`. The `staticProperty.notFound` ignore goes.
- `#[UseFactory]` stays direct-only and keeps binding `useModel(static::class)`. Inheriting it would displace children's conventional factories. An inherited or target-preserving choice is a `newFactory()` override returning `FooFactory::new()`.
- `Factory::modelName()`: delete the `UseModel` read. `$cachedModelAttributes` becomes the per-class record that the factory class was checked; the first call throws if the class carries `UseModel`. Order is then `$this->model`, then the resolver. `$model` is a default that `useModel()` and the constructor argument replace; `modelName()` is the override for a fixed target. Before, `#[UseModel]` outranked `useModel()`.

## 4. Console

- Delete `Attributes\{Signature, Description, Help, Hidden, Aliases}` and `Command::configureFromAttributes()`. `configureUsageFromAttribute()` and `Attributes\Usage` stay.
- Add to `Command` the constant map (the five names and `Symfony\Component\Console\Attribute\AsCommand`, each to its properties) and a public static check taking a `ReflectionClass`, marked `@internal` because `Application` calls it. It inspects the class only, matching what the attributes covered.
- Call it from `Command::__construct()` and from lazy discovery when the class extends `Hypervel\Console\Command`. The second call matters: with a property signature and `#[Aliases]`, lazy registration would otherwise drop the alias and never construct the command.
- `Application`: merge `extractCommandName()` and `extractCommandAliases()` into one discovery step that reflects the class and reads its default properties once, returning every name `resolve()` registers. Both helpers reflect the class today, and on the property fallback both read the defaults; once every Hypervel command uses properties that would be two reads per command. For a Hypervel command the names are the `$signature` name or `$name`, plus the `$aliases` default. For a Symfony command that does not extend `Hypervel\Console\Command`, they come from `#[AsCommand]` (its name properties are private, so the attribute is its one static form, and Symfony constructs it from it). Update the docblock on `resolve()`.
- The resolved name is still split on `|` for both families: a Hypervel `$name = 'org:audit|audits'` registers both names and Symfony constructs the alias. Strip a leading `|` before splitting. Symfony uses it to mark a hidden command, and today a hidden `#[AsCommand(name: 'org:report', aliases: ['reports'], hidden: true)]` registers an empty name the loader's own `has()` rejects. At construction, merge `$aliases` with the aliases Symfony has already set so a child adding aliases keeps any pipe aliases in the inherited name.
- Packages whose only direct use of `symfony/console` was the `AsCommand` import drop that requirement from their `composer.json`, since `hypervel/console` already requires it. Check each package for other Symfony console imports first, and update the `PackageMetadataTest` files that list the requirement.
- Remove `#[AsCommand]` and its import from the 260 framework commands that extend `Hypervel\Console\Command`. `server/src/Commands/ServerStartCommand.php` and `testbench/src/Foundation/Console/ServeCommand.php` extend Symfony's command and keep it. The 15 with neither a `$signature` nor a `$name` default get `$name` (not a signature, which would bypass their `getArguments()` and `getOptions()`); `watcher/src/Console/WatchCommand.php` then calls `parent::__construct()` with no name. Move any description, alias or hidden flag that lives only in the attribute to its property.
- Convert `ai/src/Console/Commands/{ChatCommand, MakeAgentCommand, MakeAgentMiddlewareCommand, MakeToolCommand}.php` to properties.

## 5. Form requests and Data

- `git mv` `foundation/src/Http/Attributes/{StopOnFirstFailure, ErrorBag, RedirectTo, RedirectToRoute}.php` to `data/src/Attributes/` and change the namespace to `Hypervel\Data\Attributes`. A data class has no base property for these settings, its static `errorBag()`, `redirect()`, `redirectRoute()` and `stopOnFirstFailure()` methods are the dynamic form, and `DataClassRepository` caches the fixed attribute values. `FailOnUnknownFields` stays in Foundation: both surfaces read it and `FormRequest` has no property for it.
- Update the imports in `data/src/Support/Factories/DataClassFactory.php`, `tests/Data/Support/DataClassTest.php` and `tests/Data/Support/Validation/DataValidatorTest.php`.
- Data read the Foundation names until now, and `DataAttributesCollectionFactory::mapAttributesIntoGroups()` skips attribute classes that do not exist, so an old import on a data class would be dropped silently. Reject the four exact `Hypervel\Foundation\Http\Attributes\*` names in the pass that already iterates a data class's own and inherited class attributes, pointing to the `Hypervel\Data\Attributes` imports. No extra walk and no general unknown-attribute guard.
- `FormRequest::configureFromAttributes()` keeps its name and per-class cache, which now holds only `failOnUnknownFields`. One walk from the class up to `FormRequest` rejects mapped names and finds the nearest `FailOnUnknownFields`. Delete `nearestClassWithAttribute()` and the instance assignments for the four settings.
- The map holds eight exact names: the four removed `Hypervel\Foundation\Http\Attributes\*` names and the four `Hypervel\Data\Attributes\*` names, as strings with no dependency on Data. After the move Data's class is the only one an import can resolve to, so a Laravel-style `#[ErrorBag('login')]` on a form request would otherwise keep the default bag. Add a one-line comment saying why Data's names are listed.
- `getRedirectUrl()` is unchanged: `$redirect`, then `$redirectRoute`, then `$redirectAction`. A child that switches an inherited URI to a route sets `$redirect = null` as well.

## 6. Resources

### `Collects`

Delete the attribute. `CollectsResources::collects()` uses `$this->collects`, then the naming convention. `$cachedCollectsAttributes` becomes the per-class record that the class was checked; the first call throws if the class carries `Collects`.

### `preserveKeys`

Declare the property on the trait that reads it, because `ConditionallyLoadsAttributes` is used standalone (`tests/Integration/Http/ResourceTest.php` uses it on plain anonymous classes) and owns `reindexNumericKeys()`:

```php
/**
 * Indicates if numeric keys should be preserved.
 */
protected bool $preserveKeys = false;
```

- `JsonResource` gets it through the trait; subclasses redeclare it (`protected bool $preserveKeys = true;`). `AnonymousResourceCollection` keeps its public declaration and `preserveKeys(bool)`. A protected base keeps outside reads of a wrapped model's `preserveKeys` field delegated through `__get`.
- Replace `$cachedPreserveKeysAttributes` and `hasPreserveKeysAttribute()` with one per-class cached boolean. Resolving it throws if the class carries `PreserveKeys`, then stores `(new ReflectionProperty(static::class, 'preserveKeys'))->getDefaultValue() === true`.
- `JsonResource::collection()` assigns `true` to the collection only when that boolean is `true`, so a custom `newCollection()` returning `parent::newCollection($resource)->preserveKeys()` keeps its choice. It no longer builds `new static([])`.
- `reindexNumericKeys()` resolves the same per-class boolean (for the check), then returns `$data` when `$this->preserveKeys` is true. The `property_exists` guard, its comment and the `?? false` go.
- Rename the reset in `JsonResource::flushState()`.

Behavior changes: the flag is inherited; a named resource can set it per instance; `collection()` reads the class default, so a value a constructor assigns no longer reaches it (use `Resource::collection($items)->preserveKeys($condition)`); a redeclaration must be typed `bool` and give a default (or the instance must assign it before filtering), because a typed redeclaration without one is uninitialized and reading it is a PHP error; inside a resource `$this->preserveKeys` is the flag, so a wrapped field of that name is `$this->resource->preserveKeys`.

## 7. Test seeding

`CanConfigureMigrationCommands::shouldSeed()` and `seeder()` each begin with one shared private check that throws when the test case has a `seed` or a `seeder` property. Both names are checked in both readers because the callers short-circuit: `migrateFreshUsing()` and `DatabaseTruncation` ask `seeder()` first, `WithWorkbench` asks `shouldSeed()` first, so a child's `$seed = false` under an inherited `#[Seeder]` would otherwise still seed with no error. Without an attribute the readers return `false`.

Overrides are the form for per-instance choices and for disabling inherited seeding: `shouldSeed()` returning `false` for an inherited `#[Seed]`, `seeder()` returning `false` for an inherited `#[Seeder]`. `$dropViews` and `$dropTypes` are untouched.

## 8. Framework classes to convert

Carry over the effective values; where a model relied on attribute-plus-property merging, declare the merged list.

- Models: `activity-log/src/Models/Activity.php`, `tenancy/src/Models/{ImpersonationToken, SessionHandoffToken, TenantDomain, TenantPurgeRecord}.php`, `skeletons/hypervel/app/Models/User.php`, `testbench/src/Foundation/Console/stubs/user.stub`, and under `dogfood/`: `ai/workbench/app/Models/User.php`, `modules/app/Models/User.php`, the modules' billing `Invoice` and blog `Post`.
- `dogfood/testbench-package/src/DogfoodProbeCommand.php` gets `$name = 'dogfood:probe'` in place of its attribute.
- Remove every `@phpstan-ignore hypervel.legacyModelProperty` comment.

## 9. PHPStan (`src/phpstan`)

- Delete `Rules/NoLegacyModelPropertiesRule.php`, the `noLegacyModelProperties` parameter and schema entry in `extension.neon`, its line in `phpstan.types.neon.dist`, its tests and data files, and the Model Configuration section and table rows in `src/docs/static-analysis.md`.
- `Rules/LegacyPropertyHelper.php` stays for the queue rule; remove paths and wording only the model rule used.
- `Rules/ModelAppendsRule.php` and `ReturnTypes/ModelSerializationDynamicMethodReturnTypeExtension.php`: read `$appends`, `$hidden`, `$visible` only.
- `Properties/ModelHelper::newInstanceWithoutConstructor()`: drop the `initializeHasTimestamps()` call; keep `initializeHasUniqueStringIds()` followed by `initializeModelAttributes()`, and reword its comment. Fix the `Reflection/ReflectionHelper.php` docblock that cites `resolveClassAttribute()` if it no longer applies.
- `Methods/BuilderHelper.php`, `Support/CollectionHelper.php` (`findCollectionClassDefault()`), `ReturnTypes/ModelFactoryDynamicStaticMethodReturnTypeExtension.php` (`getSelectedFactory()`): remove the static-property branches and their source-file dependency tracking; the attribute and method-override branches stay.
- Update fixtures under `tests/PHPStan` and `types/` that use a removed form.

## 10. Tests

- New rejection coverage, one data-provider test per owner where several names share a path: model (class, parent, trait; the 13 names; static `builder` and `collectionClass`), command (the six names at construction; lazy discovery with a property signature plus `#[Aliases]`), form request (eight names; a parent), a data class with a Foundation import (own and inherited), `Collects`, `PreserveKeys` (through `collection()` and through direct filtering), `UseModel`, static `$factory`, and `$seed` and `$seeder` through both readers, including a child's `$seed = false` under an inherited `#[Seeder]`.
- Console: replace `testAsCommandAttributeTakesPriorityOverSignature` with a plain Symfony command registered lazily through `#[AsCommand]` with an alias and `hidden: true`, asserting the registered names (no empty one) and looking it up by its alias first and then its name. Look up a Hypervel command by an inherited pipe alias first, then by a child’s `$aliases` entry and the primary name. `tests/Mcp/ArchTest.php` checks each command's static name instead of the attribute. Delete `tests/PHPStan/application/app/Console/Commands/BarCommandWithAttribute.php` and its registration in `tests/PHPStan/Type/GeneralTypeTest.php` (it duplicates `BarCommand` once converted). Convert every other test command a grep for `AsCommand` finds.
- New behavior coverage: `preserveKeys` inherited from a parent resource, set per instance on a named resource, `collection()` assigning only `true`, and `collection()` on a resource whose constructor types its argument with an inherited `true` default (the old dummy construction failed there).
- PHPStan: a constructorless tenant key regression, so stock `Role` and `Permission` under tenancy keep a `string`, non-incrementing key through `ModelHelper`.
- `tests/Database/DatabaseEloquentModelAttributesTest.php`: delete tests of removed attributes, leaving a `REMOVED:` comment at each upstream location. Keep tests of kept attributes and move still-valid behavior (serialized casts and settings, guard and hidden inheritance) to properties.
- Delete `testUninitializedPreserveKeysDefaultsToReindexing`. A resource can still redeclare the flag with no default, but that is no longer needed or supported now that the base supplies one; it fails with PHP's uninitialized-property error, and no guard or replacement test is added.
- Convert to the surviving form: `tests/Database/Eloquent/ModelConstructionTest.php`, `tests/Console/{CommandTest, ConsoleApplicationTest}.php`, `tests/Foundation/FoundationFormRequestTest.php`, `tests/Integration/Http/ResourceTest.php` with `Fixtures/ResourceWithPreservedKeys.php` and `Fixtures/PostResourceWithAnonymousResourceCollectionWithPaginationInformation.php` (it copies the old lookup), `tests/Database/DatabaseEloquentFactoryTest.php`, `tests/Foundation/Testing/{RefreshDatabaseTest, DatabaseMigrationsTest, DatabaseTruncationTest}.php` and `Traits/CanConfigureMigrationCommandsTest.php` (mutated `$seed`/`$seeder` values become method overrides), `tests/Integration/ClickHouse/DatabaseTruncationTest.php`, the static cache assertions in `tests/Testing/PHPUnit/AfterEachTestSubscriberTest.php` and `tests/Database/DatabaseEloquentModelTest.php`, and every other file a grep for a removed form finds in `tests/` and `types/`. `tests/Testbench/WithWorkbenchTest.fixtures.php` is left alone: its stub implements both readers and owns its constructor field.
- Permission: the existing tenant UUID, explicit integer key, `HasUlids` and restored-casts cases keep passing unchanged.

## 11. Documentation

- Rewrite every example using a removed form. Match by import, not short name: `#[Connection]`, `#[Hidden]` and `#[Description]` also exist for queues, MCP and Data. Pages: `eloquent.md`, `eloquent-serialization.md`, `eloquent-mutators.md`, `eloquent-relationships.md`, `eloquent-factories.md`, `eloquent-resources.md`, `artisan.md`, `validation.md`, `fortify.md`, `nested-set.md`, `clickhouse.md` (its `$seed` / `$seeder` wording), `tenancy.md` (its `#[AsCommand]` example), `data-objects.md`.
- `data-objects.md`: name the four `Hypervel\Data\Attributes` classes and Foundation's `FailOnUnknownFields`.
- `activity-log.md`: the example's `?string $connection` is a fatal error; declare `UnitEnum|string|null`.
- `porting-from-laravel.md`: one entry under Database for the model attributes, builder, collection and factory forms; one each under Validation, Data Objects and Testing Ports; console and resources where they fit. Each names the removed form, the replacement and the changed precedence (`$model` versus `useModel()`, `collection()` and constructor-set `preserveKeys`, inherited `static $factory` versus `newFactory()`). The console entry says to strip `#[AsCommand]` from ported commands and names the alternatives for what it could carry beyond the properties (`configure()`, repeatable `#[Usage]`, `getOptions()` for name-based commands). Extend the Inherited Properties example rather than repeating it. Also note that the deleted trait initializers (`initializeGuardsAttributes()`, `initializeHidesAttributes()`, `initializeHasTimestamps()`, `initializeHasRelationships()`) can no longer be called through `parent::`, and that logic from a custom `Command::configureFromAttributes()` moves to `configure()`.
- `docs/agents/porting-hyperf.md`: its `commands` row says commands must carry `#[AsCommand]`; they declare `$signature` or `$name`.
- `DIFFERENCES.md`: `database` (13 attributes, `UseModel`, `static $builder`, `$collectionClass`, `$factory`), `console` (five attributes and `AsCommand` on Hypervel commands), `foundation` (four form-request attributes, `$seed`, `$seeder`), `http` (`Collects`, `PreserveKeys`), `data` (the four attributes, and that a nonempty redirect URL is used before the route, unlike Spatie).
- A concise source comment where each removed upstream member would sit.

## 12. Monorepo (`main`, after the framework change is in the symlinked `0.4` checkout)

- Convert `packages/hypervel/src/workflow/src/Models/{WorkflowVersionDependency, WorkflowVersionRequirement}.php` and `apps/{sonicstack, starter}/app/Models/User.php` to properties.
- Remove `#[AsCommand]` and its import from the 29 private commands; each already has a signature. Drop the direct `symfony/console` requirement from the private packages where that import was its only use (`kafka`, `webhooks`).
- Remove the `hypervel.legacyModelProperty` suppressions.
- No private code uses a removed property form or overrides a removed initializer (checked).

## Performance

- Removed: on the constructor path that does not replay recorded state, four trait initializers and the body of `initializeModelAttributes()`, with their cached attribute lookups and override checks per model; the second reflection per command at console discovery, and the second default-property read that commands using properties would otherwise incur; the dummy `new static([])` per `JsonResource::collection()` call for resources that declared the flag.
- Added: the model check once per class at boot; the console check once per command at discovery and once per construction (commands were already reflected there); the form-request and Data checks inside existing per-class cached builds; the resource, factory and seeding checks where the replaced lookup or `property_exists` call already ran.
- `hasExplicitPrimaryKeySettings()` reads one cached boolean.

## Order of work and verification

1. Sections 1 and 2 with their framework conversions (8) and model tests.
2. Sections 3, 6, 7.
3. Sections 4, 5.
4. Section 9, then 10 and 11.
5. `composer analyse` (it also runs the types, tests and skeleton analyses), `composer test:phpstan`, the affected test files with `composer test:parallel -- --processes=4`, `composer test:testbench` (the Testbench stub changes), `composer test:dogfood` (the dogfood models and command change), then `composer lint:fix` and `composer check:native-functions`.
6. Section 12 in the monorepo, with its package and app checks.
