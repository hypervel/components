# Mandatory missing-attribute checks in Eloquent

Work in `components-modernization` on `components-modernization`. Hypervel 0.4 is greenfield. Follow the monorepo and components guides. This is a framework enhancement that removes a Laravel switch. Section 12 then updates the monorepo on `main`.

The owner has approved the behavior and cost changes listed in [Approved changes](#approved-changes).

## Contract

Reading an attribute that was not loaded on a retrieved model throws `MissingAttributeException`. There is no switch, no production opt-out and no callback.

- A model is "retrieved" when `$this->exists && ! $this->wasRecentlyCreated`. Unsaved and just-created models are exempt, because their unset columns may hold database defaults the model has not read. A read on them behaves as today: `null`, or whatever an accessor or cast makes of `null` (`AsTenantSettings` returns `[]`).
- Every read path is covered: `$model->key`, `$model['key']`, `getAttribute()`, `getAttributeValue()`, relation key reads and eager loading.
- `isset($model->key)`, `$model->key ?? $default`, `empty()` and `offsetExists()` stay lenient, for the probed model and key only. Code that the probe runs (an accessor, a relation method, a caster) still throws when it reads a different missing attribute. `Arr::get()`, `data_get()`, `Arr::has()` and collection `pluck`/`where`/`sum` by key name probe first, so they stay lenient too.
- An accessor (`Attribute` or `get...Attribute`) with no stored column is a virtual attribute and still runs.
- `getOriginal()` keeps its current behavior, and `getAttribute('')` still returns `null`.
- `Model::shouldBeStrict()`, `preventLazyLoading()` and `preventSilentlyDiscardingAttributes()` are unchanged apart from `shouldBeStrict()` no longer setting a third flag.

### Evidence

- Prototype at `e8eeeb5db`, full suite of 73,704 tests. With the rule, the probe and the cast check only: 278 failures in 52 files. Adding the write checks, `Guard::getNames()`, the Passport owner reads, `cloneTenant()`, `ChangeDetector` and nested set: 97 failures in 39 files, every one a test expectation or fixture listed in sections 9 and 10. The prototype forced the old getter to `true` instead of removing the switch and marked only `AsCollection`. The Passport `Client` reads, the section 7 helpers and the final nested-set predicates were run per package (`tests/Passport`, `Mcp`, `Oidc`, `Fortify`, `Notifications`, `NestedSet`), with only the expected failures.
- Strict `isset`/`??` was tried and rejected: `Arr::get($user, 'settings.theme')` and `Arr::has()` probe the literal dotted key first and would throw on fully loaded models. It also broke the cursor paginator, `ConditionallyLoadsAttributes` and Passport's client checks.
- Timings, ns per call, PHP 8.5, CLI OPcache on, JIT off, `opcache.file_update_protection=0`. "Switch on" is today's code with `preventAccessingMissingAttributes()`.

| Case | Today, switch off | Today, switch on | This design |
|---|---:|---:|---:|
| Read a loaded column | 145 | 144 | 145 |
| Read a virtual class cast | 1,193 | 1,366 | 1,200 |
| `isset` on a loaded column | 193 | 380 | 177 |
| `isset` on a loaded relation | 184 | 367 | 226 |
| `isset` on a virtual accessor | 857 | 1,063 | 1,008 |
| `isset` on a missing name | 804 | 1,104 | 1,035 |
| `data_get()` on a missing name | 1,716 | 2,310 | 2,129 |

Loaded-column reads do not change. The virtual class cast figure predates the final cast check and is remeasured in section 13. Against the switch being off, a probe that finds nothing costs about 230 ns more, a probe of a virtual accessor about 150 ns more and a probe of a loaded relation about 40 ns more. All are cheaper than with the switch on. Three other designs were measured and rejected: a per-instance probe key (cheapest, but two coroutines sharing a model see each other's probe), catching the exception (a miss costs 1,500 to 6,000 ns, growing with stack depth) and a second lookup path for probes (duplicates attribute resolution and falls off a cliff for models that override `getAttribute()`).

### Approved changes

1. The probe costs above: missing names, virtual accessors and loaded relations. Any further meaningful regression found in section 13 comes back for approval before it is adopted.
2. `increment`, `decrement`, their `Each` forms and `column->path` writes throw on any stored model, including a just-created one, when the column is not loaded (section 5). Laravel computes from `null`. This breaks the common `create([...])` followed by `increment('views')` when `views` was left to a database default: the result was right for a default of 0 and wrong for any other default or `NULL`. Eight framework tests use that form. The fix at each call is to pass the initial value to `create()`, call `refresh()`, or use `#[Refreshes]`. Rejected alternative: reading the column back after the statement, which hides a query in every such call.
3. New public contract `Hypervel\Contracts\Database\Eloquent\RequiresRetrievedAttribute` (section 4). It is the only new public API; the other new methods are internal. In memory, incrementing a loaded `null` counter leaves it `null`, as the statement does; Laravel sets it to the amount.
4. `Model::preventAccessingMissingAttributes()`, `preventsAccessingMissingAttributes()` and `handleMissingAttributeViolationUsing()` reject every call (section 2). `Hypervel\Sentry\Integration::missingAttributeViolationReporter()` and its reporter class are removed (section 8).
5. Nested-set `isRoot()`, `isLeaf()`, `isChildOf()`, `isSiblingOf()` and the ancestry predicates throw when a column they need was not selected, including a scope column, instead of answering `false` (section 9).
6. Tests that pass a partly filled, just-created user to `actingAs()` must complete the fixture or reload the user (section 10). `actingAs()` keeps clearing `wasRecentlyCreated`, as Laravel does.
7. User models whose table has no `remember_token` or password column must say so (section 8, Auth).
8. Other behavior that changes for a model loaded without a column: Passport `Client::firstParty()`, `stateless()`, `hasScope()` and `confidential()` throw instead of treating the client as trusted, not stateless, unrestricted or public; Scout's `getScoutKey()` throws `MissingAttributeException` instead of `LogicException` for an omitted key; a tenant-scoped write throws `MissingAttributeException` instead of `TenancyException` for an omitted `tenant_id`.

## 1. The rule and the probe

`src/database/src/Eloquent/Concerns/HasAttributes.php`, `throwMissingAttributeExceptionIfApplicable()`:

```php
/**
 * Throw a missing attribute exception for a retrieved model, unless the attribute is being checked for existence.
 *
 * @throws MissingAttributeException
 */
protected function throwMissingAttributeExceptionIfApplicable(string $key): mixed
{
    if ($this->exists && ! $this->wasRecentlyCreated) {
        $check = CoroutineContext::get(self::EXISTENCE_CHECK_CONTEXT_KEY);

        if ($check === null || $check->model !== $this || $check->key !== $key) {
            throw new MissingAttributeException($this, $key);
        }
    }

    return null;
}
```

New `src/database/src/Eloquent/ExistenceCheckState.php`, modeled on `RecursionState`:

```php
/**
 * The attribute one coroutine is checking for existence.
 *
 * It follows one call stack, so it is not copied to child coroutines.
 *
 * @internal
 */
class ExistenceCheckState implements NonCopyableContext
{
    /**
     * The model being checked.
     */
    public ?Model $model = null;

    /**
     * The attribute being checked.
     */
    public ?string $key = null;
}
```

`Model.php`: replace `MISSING_ATTRIBUTE_ACCESS_SUPPRESSED_CONTEXT_KEY` and its docblock with

```php
/**
 * Context key for the attribute being checked for existence.
 */
protected const string EXISTENCE_CHECK_CONTEXT_KEY = '__database.model.existence_check';
```

and replace the body of `offsetExists()` after the integer-offset normalization:

```php
// These names resolve without reporting this name as missing, so the check needs no record.
if (array_key_exists($offset, $this->attributes)
    || ! $this->exists
    || $this->wasRecentlyCreated
    || (array_key_exists($offset, $this->relations)
        && (static::$directRelations[static::class][$offset] ?? $this->readsRelationDirectly($offset))
        && ! array_key_exists($offset, $this->casts)
        && $offset !== $this->primaryKey)) {
    return $this->getAttribute($offset) !== null;
}

$check = CoroutineContext::get(self::EXISTENCE_CHECK_CONTEXT_KEY)
    ?? CoroutineContext::set(self::EXISTENCE_CHECK_CONTEXT_KEY, new ExistenceCheckState);
$previousModel = $check->model;
$previousKey = $check->key;
$check->model = $this;
$check->key = $offset;

try {
    return $this->getAttribute($offset) !== null;
} finally {
    $check->model = $previousModel;
    $check->key = $previousKey;
}
```

- The relation condition is the one `getAttribute()` uses for its direct loaded-relation return, copied whole. A looser one is wrong: a declared cast of the same name wins over a loaded relation, and a relation named like a base model method is never returned.
- Saving and restoring the previous pair keeps nested probes correct (an accessor that probes another name).
- The holder is one object per coroutine, created on the first probe that needs it. A plain array would be copied into forked children by `CoroutineContext::prepareForCopy()`.
- Do not add a shortcut for names with an accessor. It was measured and costs as much as the record.

## 2. Remove the switch

`Model.php`:

- Delete `$modelsShouldPreventAccessingMissingAttributes`, `$missingAttributeViolationCallback` and their two lines in `flushState()`.
- `shouldBeStrict()`: drop the third call. Title: "Indicate that models should prevent lazy loading and silently discarding attributes."
- Replace the three methods with guided rejections, so ported code gets a precise message instead of `Cannot instantiate abstract class` from `__callStatic()`. Follow `DatabaseManager::build()`:

```php
/**
 * Prevent accessing missing attributes on retrieved models.
 *
 * @throws RuntimeException Always - reading a missing attribute on a retrieved model always throws in Hypervel
 */
#[Unsupported('Reading a missing attribute on a retrieved model always throws.')]
public static function preventAccessingMissingAttributes(bool $value = true): never
{
    throw new RuntimeException(
        'Model::preventAccessingMissingAttributes() is not supported in Hypervel. '
        . 'Reading a missing attribute on a retrieved model always throws, so remove this call.'
    );
}
```

Remove `#[BootOnly]` from all three. `handleMissingAttributeViolationUsing(?callable $callback): never` says "...always throws a MissingAttributeException. Report it from the exception handler instead." `preventsAccessingMissingAttributes(): never` says "...always throws, so remove this check." Keep each where it is today.

- Delete `types/Database/Eloquent/Model.php:43`.

## 3. Read paths

`getAttribute()` needs no change: its two tail calls already go through the rule.

`transformModelValue()`: replace the body of the cast branch and add the plain check before the date branch. Keep the upstream comment above the cast branch.

```php
if ($this->hasCast($key)) {
    // Every cast except a custom class converts the stored column, so a retrieved model must have it.
    // The check comes before castAttribute() so a model's own conversion cannot supply a value for it.
    if (! array_key_exists($key, $this->attributes)
        && $this->exists
        && ! $this->wasRecentlyCreated
        && ($this->isEnumCastable($key) || ! $this->isClassCastable($key))) {
        return $this->throwMissingAttributeExceptionIfApplicable($key);
    }

    return $this->castAttribute($key, $value);
}

if ($value === null && ! array_key_exists($key, $this->attributes)) {
    return $this->throwMissingAttributeExceptionIfApplicable($key);
}
```

- Use the existing per-model enum and class checks. They distinguish primitives and enums from custom casters and reject invalid cast classes. The check belongs before `castAttribute()` so an override cannot supply a default for an omitted primitive or enum.
- In `castAttribute()`, skip the primitive conversions only for `null` on an omitted retrieved key. Only a custom class cast can reach that point from `transformModelValue()`. Keep enum and class dispatch shared. Check the conditions inline to avoid extra calls on loaded values.
- In `castAttributeForArray()`, resolve the cast type just after calling `castAttribute()`, then return immediately for a `null` result. Type resolution still validates decimal scales even if an override returns `null` directly.
- The plain check covers `getAttributeValue()` on a name with no cast or accessor, including the empty name: nothing calls it that way, and `getAttribute('')` returns before reaching it. `getOriginal()` runs on a new instance and stays lenient.

## 4. Class casts

A caster may be virtual (a value object built from other columns, its own key never stored) or may convert the column named by its key. Only the caster knows which.

New `src/contracts/src/Database/Eloquent/RequiresRetrievedAttribute.php`:

```php
/**
 * Marks a caster that converts the stored column named by its key.
 *
 * Reading the attribute on a retrieved model that did not load that column throws instead of calling the caster.
 */
interface RequiresRetrievedAttribute
{
}
```

`getClassCastableAttributeValue()`, after `$caster = $this->resolveCasterClass($key);`:

```php
if (! array_key_exists($key, $this->attributes)
    && $this->exists
    && ! $this->wasRecentlyCreated
    && ($caster instanceof CastsInboundAttributes || $caster instanceof RequiresRetrievedAttribute)) {
    return $this->throwMissingAttributeExceptionIfApplicable($key);
}
```

An inbound-only caster returns the raw column, so it always requires it.

Add the marker to the `implements` list of the caster each of these returns or is (all read only `$value` or `$attributes[$key]`):

- `src/database/src/Eloquent/Casts`: `AsArrayObject`, `AsBinary`, `AsCollection`, `AsEncryptedArrayObject`, `AsEncryptedCollection`, `AsEnumArrayObject`, `AsEnumCollection`, `AsFluent`, `AsHtmlString`, `AsStringable`, `AsUri`, `AsVector`. The marker goes on the anonymous class `castUsing()` returns.
- `src/data/src/Eloquent/DataEloquentCast.php`, `DataCollectionEloquentCast.php`.
- `src/tenancy/src/Casts/AsTenantSettings.php` (returns `[]` for `null`, so an omitted column would read as empty settings).
- `src/clickhouse/src/Eloquent/Casts/AsMap.php`. The check lives in Eloquent, not the caster: `AsMap::compare()` calls its own getter with empty attributes.

## 5. Writes that read the stored value

These compute a new value from the stored one, so an unloaded column gives a wrong write on any stored model. Example on SQLite: a just-created row with a default of 5 incremented once holds 1 in memory and 6 in the database; a `meta->theme` update on a model without `meta` replaces the whole stored document.

`Model::incrementOrDecrement()`, after the `! $this->exists` return:

```php
if (! array_key_exists($column, $this->attributes)) {
    throw new MissingAttributeException($this, $column);
}

if ($this->isClassDeviable($column)) {
    $this->{$column} = $this->deviateClassCastableAttribute($method, $column, $amount);
} elseif ($this->attributes[$column] !== null) {
    // The statement leaves a null column null. The stored value is tested, as an accessor may not return null for it.
    $this->{$column} = $this->{$column} + ($method === 'increment' ? $amount : $amount * -1);
}
```

`incrementOrDecrementEach()`: check every column in one loop before the loop that changes the model, then apply the same stored-`null` rule per column.

`HasAttributes::fillJsonAttribute()`, after `mergeAttributeFromCachedCasts($key)`:

```php
if ($this->exists && ! array_key_exists($key, $this->attributes)) {
    throw new MissingAttributeException($this, $key);
}
```

A loaded `null` root still becomes a new document.

## 6. Relations

- `MorphTo::getResults()`: call `$this->parent->ensureMorphTypeIsLoaded(...)` unconditionally.
- `HasRelationships::ensureMorphTypeIsLoaded()`, `BelongsTo` key reads and `Relation` key reads need no change. A missing foreign key now throws from `$model->{$foreignKey}` on lazy loads, eager loads, joined loads and `asArray()` reads, instead of resolving to "no related model".
- `isset($book->author)` with `author_id` unloaded throws for `author_id`. It must not cache a `null` relation.

## 7. Core helpers that guard a backing column

A model may define an accessor for these columns, and an accessor hides an omitted column. Keep the check, routed through the one rule:

```php
// SoftDeletes::trashed()
if (! array_key_exists($deletedAtColumn, $this->attributes)) {
    $this->throwMissingAttributeExceptionIfApplicable($deletedAtColumn);
}
```

Same shape in `DatabaseNotification::readAt()` (`read_at`) and `Fortify\TwoFactorAuthenticatable::hasEnabledTwoFactorAuthentication()` (`two_factor_secret`, and `two_factor_confirmed_at` when confirmation is required). Remove their `exists`/`wasRecentlyCreated` conditions and unused imports.

Keep every `null`-key check that throws `MissingAttributeException` (`Model::setKeysForSelectQuery()`, `setKeysForSaveQuery()`, `Collection::loadAggregate()`/`fresh()`/`toQuery()`, `AsPivot::getPivotKeyForQuery()`, `MorphPivot`). They also reject loaded `null` keys and just-created models.

## 8. Framework packages

| Code | Change |
|---|---|
| `permission/src/Guard.php:61` | `$model->hasAttribute('guard_name') ? $model->getAttributeValue('guard_name') : null`. A user model normally has no such column; one that declares it and omits it from a projection still throws. Clears about 120 failures. |
| `permission/src/Traits/HasRoles.php` `roleAttribute()` | `return enum_value($role[$key] ?? null);` and retitle "Read a role attribute as `pluck` and `whereStrict` would." `Permission/Integration/CacheTest::testStrictRoleChecksTreatOmittedNamesAndGuardsAsMissing` keeps passing; drop "Strict" from its name. |
| Permission, everything else | Keep `permissionName()`, `guardName()` on `Role` and `Permission`, `Guard::getRoleOrPermissionGuard()`, `requireModelKey()`, `requireAssignedModelKey()`, `DefaultTeamResolver` and `WildcardPermission:62`. They also reject just-created rows, unsaved models, `null` values, or a name an accessor supplies for an omitted column, any of which could hide a denial. |
| `activity-log/src/Models/Concerns/LogsActivity.php:555` | Remove the `if ($model::preventsAccessingMissingAttributes())` wrapper; keep its body. Comment: "A projected-out column has no known value in this snapshot. Give it a null value on the clone so accessors and casts still run." |
| `activity-log/src/Support/ChangeDetector.php` `resolveRelatedModel()` | See below. |
| `data/src/Normalizers/Normalized/NormalizedModel.php:70` | `catch (MissingAttributeException $exception) { if (! $exception->isFor($this->model, $name)) { throw $exception; } return ...Unknown; }`. An accessor that reads another missing column now surfaces. |
| `passport/.../Observers/PassportCredentialObserver.php:48` | `$owner = $client !== null && $client::hasGlobalScope(TenantCredentialScope::class) ? $client->getAttribute('tenant_id') : null;` |
| `passport/.../Http/Controllers/AuthorizationController.php:94` | `$owner = $client::hasGlobalScope(TenantCredentialScope::class) ? $client->getAttribute('tenant_id') : null;` Shared clients have no `tenant_id` column. This is the test `TenantPassportCache:43` and `TenancyIntegration:599` already use. |
| `passport/src/Client.php` | Read the columns instead of probing the stored array, so a client loaded without them is rejected instead of looking trusted, unrestricted or public. Hypervel requires its own client schema (`passport.md:912`). `firstParty()`: `$this->owner_id === null && ! $this->third_party`. `stateless()`: `$this->registration_id !== null`. `hasScope()`: `$scopes = $this->scopes; return $scopes === null \|\| $this->scopeExistsIn($scope, $scopes);`. `confidential()`: keep the method branch first with `$this->token_endpoint_auth_method`, then `return (bool) $this->secret;` (`empty()` would probe and stay lenient). A loaded `null` `scopes` stays unrestricted. |
| `tenancy/src/TenancyState.php` `cloneTenant()` | Copy `wasRecentlyCreated` to the clone. A just-created tenant cloned into a child coroutine otherwise becomes a strict partial model. |
| `tenancy/src/Observers/TenantScopedObserver.php` | No logic change. An omitted `tenant_id` now throws `MissingAttributeException` from the read at line 138. Trim the `TenancyException` message to "...requires a non-empty [tenant_id] owner attribute. Use a raw query for a deliberate no-events write." |
| `scout/src/Searchable.php` `getScoutKey()` | No change. An omitted key now throws from `getKey()`. The `LogicException` stays for keyless models and loaded `null` keys, which must not reach an engine as a `null` identity. |
| `sentry/src/Integration.php` | Delete `missingAttributeViolationReporter()` and `Integration/ModelViolations/MissingAttributeModelViolationReporter.php`. The exception reaches the handler Sentry already reports from. |

`MissingAttributeException`:

```php
private readonly int $modelId;

public function __construct(Model $model, private readonly string $key)
{
    $this->modelId = spl_object_id($model);
    // message unchanged
}

/**
 * Determine whether the exception reports the given model, and attribute when one is given.
 *
 * @internal
 */
public function isFor(Model $model, ?string $key = null): bool
{
    return $this->modelId === spl_object_id($model) && ($key === null || $this->key === $key);
}
```

It keeps an object ID, not the model, so a reported exception retains nothing. Callers compare immediately in the `catch`, while the model is alive.

`ChangeDetector::resolveRelatedModel()`, inside the existing `try`:

```php
$missingMorphType = $relation instanceof MorphTo
    && $relation->eagerLoadingPlaceholder
    && $relation->getParentKey() !== null;

if ($missingMorphType) {
    $relatedModel->ensureMorphTypeIsLoaded($relation->getMorphType(), $relation->getForeignKeyName());
}
} catch (MissingAttributeException $exception) {
    if (! $exception->isFor($relatedModel)) {
        throw $exception;
    }

    // A partial snapshot can lack the columns that name the related model, so its value is unknown.
    return null;
}
```

The old code stored a `null` relation on the model, which hid the missing column from later reads. A loaded but empty morph type still stores `null`, as before.

### Auth

No trait change. `Authenticatable` reads `remember_token` on logout and the password on login, and both now throw when the column was not loaded.

- A model whose table has no `remember_token` column overrides `getRememberTokenName(): string` to return `''` (the trait already returns `null` for an empty name). Redeclaring `$rememberTokenName` is a PHP fatal in a class that uses the trait directly.
- A model with no password column overrides `getAuthPassword()` to return `null`.

`SessionGuard::login()` reads the identifier and password and, when requested, ensures the remember token is set before updating the session. A missing column must leave the session identity and ID unchanged. Queue the cookie after rotation.

In `logout()` and `logoutCurrentDevice()`, clear storage first, then use `try`/`finally` around token rotation and event dispatch to forget the user and mark the guard logged out even on failure. Otherwise response middleware can issue a fresh Passport cookie for the cleared user. Cover both missing login credentials, a missing logout token and a throwing current-device listener in `AuthGuardTest`.

## 9. Nested set

The package documents and tests its own `LogicException` contract for projections (relations, tree building, node helpers) and supports key-only structural writes that reload from the write connection. Keep that contract. Change only the places that detected an omitted column by reading it. Do not rewrite its presence checks into base exceptions: that would change four documented behaviors and about thirty tests for no gain.

`HasNode.php`:

- `findPersistedNodeAttributes()`, `appendOrPrependTo()` (`$parent`), `isSameNode()` (both nodes): test the key with `isset($node->attributes[$node->getKeyName()])` instead of `getKey() === null`.
- Add `protected function hasLoadedBounds(): bool` returning `isset($this->attributes[$this->getLftName()], $this->attributes[$this->getRgtName()])`. `ensureBoundsLoaded()` uses it.
- `ensureBoundsLoaded()` and `ensureScopeLoaded()` become `public` with `@internal`, as `HasRelationships::ensureMorphTypeIsLoaded()` is.
- `assertNotDescendant()`:

```php
// A node with omitted columns is compared again once saving has reloaded them.
if ($node === $this
    || $this->isSameNode($node)
    || ($this->hasLoadedBounds()
        && $node->hasLoadedBounds()
        && $this->hasCompleteNestedSetScope()
        && $node->hasCompleteNestedSetScope()
        && $node->isDescendantOf($this))) {
    throw new LogicException('Node must not be a descendant.');
}
```

- `setParentIdAttribute()`: read `getParentId()` only inside `if (array_key_exists($parentIdName, $this->attributes))`.
- Add `public function getNestedSetScopeAttributes(): array`, marked `@internal`, returning `$this->getScopeAttributes()` ("Get the names of the attributes that partition nested set trees."). The protected hook models override stays as it is. Names were read as `array_keys($model->getNestedSetScope())`, which now reads the values.
- `getNestedSetScopeKey()`: the `incomplete:` key applies when `(! $this->exists || $this->wasRecentlyCreated) && ! $this->hasCompleteNestedSetScope()`. `isSameScope()` becomes `return $this->getNestedSetScopeKey() === $node->getNestedSetScopeKey();`. Unsaved and just-created incomplete nodes still never match a real scope (`NestedSetTest::testIncompleteScopeKeysCannotMatchEachOther`); a retrieved node without its scope column now throws in a predicate.
- `isRoot()` reads the parent first so a retrieved node without it throws, and keeps answering `false` for an unsaved node that has no parent attribute yet: `return $this->getParentId() === null && array_key_exists($this->getParentIdName(), $this->attributes);`
- `isSiblingOf()` drops its two `array_key_exists` conditions.
- The two descendant predicates check tree and row identity once and share the interval comparison, so the same row needs only its key:

```php
public function isDescendantOf(self $other): bool
{
    return $this->exists
        && $other->exists
        && $this->isSameTree($other)
        && ! $this->isSameNode($other)
        && $this->isInsideBoundsOf($other);
}

public function isSelfOrDescendantOf(self $other): bool
{
    return $this->exists
        && $other->exists
        && $this->isSameTree($other)
        && ($this->isSameNode($other) || $this->isInsideBoundsOf($other));
}

/**
 * Determine whether the node's left bound lies inside the other node's bounds.
 */
protected function isInsideBoundsOf(self $other): bool
{
    $lft = $this->getLft();
    $otherLft = $other->getLft();
    $otherRgt = $other->getRgt();

    return $lft !== null && $otherLft !== null && $otherRgt !== null && $lft > $otherLft && $lft < $otherRgt;
}
```

`isLeaf()` and `isChildOf()` need no edit; they throw through `getLft()`, `getRgt()`, `getParentId()` and `getKey()`.

`Eloquent/QueryBuilder.php`: `ensureUsableNodeForPositionalQuery()` replaces its bounds and scope blocks with `$node->ensureBoundsLoaded(); $node->ensureScopeLoaded();` (same messages). The five `array_keys(...->getNestedSetScope())` uses become `->getNestedSetScopeAttributes()`.

`Eloquent/BaseRelation.php`: `scopeValues()` becomes `scopeAttributes()` returning `getNestedSetScopeAttributes()` (its four callers only used the names); `matchKey()` returns `isset($model->getAttributes()[$model->getKeyName()]) ? (string) $model->getKey() : null`; `prepareEagerModels()` uses `matchKey()`. `AncestorsRelation`, `DescendantsRelation` and `SiblingsRelation` use `scopeAttributes()`.

`Eloquent/Collection.php`: `getRootNodeId()` and `groupNodesByParent()` test the key with `isset($node->getAttributes()[$node->getKeyName()])`.

Tests (`NodeTestBase`, `ScopedNodeTestBase`): with the above, all pass unchanged except:

- `testLeafPredicateTreatsMissingBoundsAsFalse` and `testAncestryPredicatesTreatMissingBoundsAsFalse`: rename to `...RequireLoadedBounds` and expect `MissingAttributeException` naming the omitted bound, per predicate.
- `testStrictSiblingRelationsRequireASelectedParentKey` and `testAncestorsByNodeWithoutSelectedKey`: `assertNull($node->getKey())` becomes `assertArrayNotHasKey('id', $node->getAttributes())`.
- Add: `isRoot()`, `isChildOf()` and `isSiblingOf()` without `parent_id`, and a scoped predicate without its scope column, each throw. `isRoot()` on an unsaved node with no parent attribute is `false`. A just-created node with an incomplete scope does not match a node whose scope is `null`.

## 10. Tests

Remove every call to the removed methods. Leave `shouldBeStrict()` calls alone: tests use them for lazy loading and discarded attributes (`BelongsToManyPivotEventsTest`, the JSON:API `TestCase`, `ThrottleRequestsTest`, `ResourceTest`). A test that set the switch to `false` to show a package check throws anyway keeps its assertions. Where removing a toggle leaves two identical assertions, as in `testAnEmptyAttributeNameIsNeverRead`, drop the second. Files: `tests/Database/DatabaseEloquentModelTest.php`, `DatabaseEloquentComparesRelatedModelsTest.php`, `DatabaseEloquentWithCastsTest.php`, `Eloquent/ModelAttributeShortcutsTest.php`, `tests/ActivityLog/Traits/DetectsChangesRegressionTest.php`, `tests/Data/Normalizers/Normalized/NormalizedModelTest.php`, `tests/Fortify/{AuthenticatedSessionControllerWithTwoFactorTest,InteractsWithTwoFactorStateTest,TwoFactorAuthenticatableTest}.php`, `tests/Integration/Database/{EloquentArrayReaderTest,EloquentCollectionFreshTest,EloquentCollectionLoadCountTest,EloquentModelRefreshTest,EloquentModelTest,EloquentMorphToTouchesTest,Eloquent/SoftDeletesTest}.php`, `tests/Integration/Http/ResourceTest.php`, `tests/Integration/Notifications/DatabaseNotificationTest.php`, `tests/Mcp/Unit/Server/RegistrarTest.php`, `tests/Pagination/CursorPaginatorTest.php`, `tests/Passport/Feature/ClientTest.php`, `tests/Scout/Feature/SearchableModelTest.php`, and in `tests/Permission`: `DeniedPermissionTest`, `GuardTest`, `Integration/CacheTest`, `Models/{PermissionTest,RoleTest}`, `Traits/{HasAssignedModelsTest,HasPermissionsTest,HasRolesTest,TeamScopeTest,WildcardHasPermissionsTest}`.

`DatabaseEloquentModelTest`:

- Delete `testUsesOverriddenHandlerWhenAccessingMissingAttributes`, `testExistenceCheckSuppressesCustomMissingAttributeCallbackOnlyLocally` and `testDisabledMissingAttributeStrictnessDoesNotTouchCoroutineContext`; drop the two removed statics from `testFlushStateRestoresStaticState`.
- Keep the rest without toggles. Rename `MissingAttributeSuppressionModel` to `ExistenceCheckModel` and the three `...Suppression...` tests to say "existence check". Their fixtures preload the probed key, which now returns before a check is recorded, and an accessor on the probed key cannot show same-key behavior because `transformModelValue()` runs getters before the missing check. Replace the three accessors and the `usleep()` calls with:
  - `getVirtualAttribute()`, which reads another missing attribute (the different-key case);
  - a one-shot hook for the same-key cases: `public ?Closure $duringExistenceCheck = null;` and a `getAttribute()` override that, when the hook is set, clears it, calls it, then returns `parent::getAttribute($key)`. `offsetExists()` calls `getAttribute()` after recording the check, so the hook runs inside a probe of a genuinely missing key, and later reads of that key skip it.
- Add one test that each removed method throws its message. If the tests analysis reports the calls, ignore `hypervel.unsupportedCall` on those lines.

Expectation changes, by cause:

| Cause | Tests | Change |
|---|---|---|
| Upstream asserts an unselected column reads `null` | `DatabaseEloquentHasManyThroughIntegrationTest` and `Integration/Database/EloquentBelongsToManyTest` (`testFindOr*`), `DatabaseEloquentIntegrationTest` (`testFindOr*`, `...HydratedWithSoleQuery`), `EloquentModelLoadCountTest`, `EloquentMorphCountEagerLoadingTest`, `EloquentMultiDimensionalArrayEagerLoadingTest::testItMixesConstraintsFromDotNotation` | The assertion only shows which columns were selected: `assertNull($model->x)` becomes `assertArrayNotHasKey('x', $model->getAttributes())`. |
| Upstream asserts the read itself | `EloquentStrictLoadingTest::testStrictModeDoesntThrowAnExceptionOnAttributes` | Rename to `testAnUnselectedAttributeThrowsUnderStrictLoading` and expect `MissingAttributeException` from the read. |
| Unselected foreign key | `EloquentJoinedRelationsTest::testUnselectedForeignKeyDoesNotHydrateAnOwner`, `EloquentArrayReaderTest` (two) | Expect `MissingAttributeException` for the key. In `EloquentArrayReaderTest`, move the `firstOrFail('title')` and `select('title')` cases out of the two long tests into the existing missing-key test, and assert the model read and the array read separately. |
| Missing morph type | `EloquentMorphToTouchesTest::testProjectedMorphIdCannotReadOrTouchTheSourceRow` | The read and the `withDefault()` projection both throw. Keep the raw attribute, touch, query and association assertions. |
| Keyless pivot | `EloquentPivotTest::testPivotConvenientHelperReturnExpectedResult` | `PivotTestCollaborator` declares `protected ?string $primaryKey = null;`. Keep its composite queue-ID assertion. |
| Keyless subject | `Permission/Traits/HasRolesTest::testSavingACleanKeylessPersistedSubjectDoesNotRequireItsKey` | `assertArrayNotHasKey` on the key. |
| Scout | `SearchableModelTest::testExistingModelMissingItsDefaultScoutKeyCannotBeIndexed` | Expect `MissingAttributeException` for `id`. Add a stored model with a loaded `null` key, which still gets the `LogicException`. |
| Tenant owner | `Tenancy/TenantAuthCacheTest::testMissingOrChangedOwnersFailBeforePersistence` | The three partial-model cases expect `MissingAttributeException` naming `tenant_id`. |
| Fixture built without a column the code reads | `Tenancy/TenantDomainCommandsTest::testRunsStableIdDomainMutations` (`disabled_at`), `Database/Eloquent/CustomBuilderForwardingTest` (`id`) | Add the column to the fixture's raw attributes. |
| User fixture has no `password` or `remember_token` column, or a just-created user is passed to `actingAs()`/`login()` without it | `ActivityLog/Support/{ActivityLoggerTest,CauserResolverTest}`, `Fortify/{AuthenticatedSessionControllerTest,ConfirmablePasswordControllerTest,TwoFactorAuthenticationControllerTest,Tenancy/FortifyTenancyIntegrationTest}`, `Oidc/{LogoutFlowTest,Tenancy/OidcFlowTest,Tenancy/OidcTenantServersTest}`, `Passkeys/Feature/Controllers/{PasskeyLoginControllerTest,PasskeyLoginTest,PasskeyRegistrationTest}`, `Passkeys/Tenancy/PasskeysTenancyIntegrationTest`, `Passport/Tenancy/{PassportOAuthFlowTest,PassportTenantServersTest}`, `Sanctum/FrontendRequestsAreStatefulTest`, `Tenancy/TenantHttpRoutesAndGroupsTest`, `Workbench/Integrations/Auth/AuthenticationTest` | Look at the fixture's table. No such column: apply the Auth rule from section 8 to the fixture model. Column exists: fill it in the factory or creation call; use `->fresh()` only where the test's point is a reloaded user. |
| Increment on a just-created model whose column was left to a default | `Integration/Database/EloquentUpdateTest` (five tests on `views`), `Permission/PartitionModelTest` (two on `counter`), `Tenancy/TenantModelTest::testTenantRootRejectsInstanceCounterMutation` (`quota`) | Pass the initial value when creating the model. The tenant test must still reach its `TenantLifecycleException`, so give the tenant a loaded value for the column it increments. |
| Passport client built without a column | `Passport/Feature/ClientTest::testFirstPartyClientsExcludeOwnedAndThirdPartyClients`, `testScopesWhenColumnDoesNotExist` | Add `third_party` to the rows that omit it. The scopes test expects `MissingAttributeException`; rename it `testScopesRequireTheColumn`. Add stored clients that throw: no `third_party`; no `registration_id`; no `token_endpoint_auth_method`; a loaded `null` auth method with no `secret`. A loaded auth method must still answer without reading `secret`. |
| Sentry | `Sentry/Integration/ModelViolationReportersTest` | Drop the missing-attribute registration; move the callback, callable and duplicate tests to `discardedAttributeViolationReporter()`. |

New regression tests (extend the files above; `tests/Database/DatabaseEloquentModelTest.php` unless a database is needed):

Extend the existing primitive-cast, unsaved, just-created, nested and throwing-accessor tests instead of adding a second set.

- Each read path throws on a retrieved model: property, array access, `getAttribute()`, `getAttributeValue()`, a primitive cast, an enum cast, a marked class cast, an inbound-only cast. On unsaved and just-created models each still reaches its accessor or cast. A virtual class cast and a virtual accessor still resolve.
- Probes: `isset`, `??`, `empty`, `Arr::get`, `data_get` return the default for a missing name, including a missing primitive cast and marked class cast.
- Different key: `isset($model->virtual)` throws for the attribute the accessor reads.
- Same key, through the hook during `isset($model->missing)`: reading `missing` on a second retrieved model throws; after a nested `isset($model->other)` returns `false`, the outer probe still returns `false`; when the hook throws, its exception propagates and a later plain read of `missing` throws `MissingAttributeException`.
- Coroutines, through the hook: the hook signals one channel and waits on another; a sibling coroutine reads `$model->missing` in between, gets the exception, then releases the probe, which returns `false`. A child started in the hook with `Coroutine::fork()` gets the exception for the same model and key.
- `isset($book->author)` with `author_id` unloaded throws and leaves `relationLoaded('author')` false.
- `ModelAttributeShortcutsTest`: a retrieved partial `CastingPost` throws for `views` (int) and `status` (enum) and probes `false`; loaded `null` and new models still reach its `castAttribute()`. The same four cases for a model whose `castAttribute()` returns `[]` for a `null` array cast.
- `mergeCasts()` after a read changes whether a missing key throws.
- Increments: unloaded column throws on retrieved and just-created models and writes nothing; `Each` forms change nothing when the second column is missing; a loaded `null` stays `null` in the stored attributes and in the database, on a model whose accessor returns 0 for `null`; deviable casts still work.
- JSON writes: absent root throws on a stored model; loaded `null` root creates the document; a nested key keeps its siblings.
- `SoftDeletes::trashed()`, `DatabaseNotification::read()`/`unread()` and Fortify: a model with a nullable accessor on the column still throws when the column is omitted.
- `Guard::getNames()`: a user with no guard attribute falls back to config; a user model that casts `guard_name` and omits it throws.
- `TenancyState::cloneTenant()` keeps `wasRecentlyCreated`.
- `DetectsChangesRegressionTest::testProjectedMorphRelationNeedsItsTypeToRecordARelatedValue`: before its `setRelation()` call, assert the projected model has no `target` relation loaded. Add a relation whose method reads a missing attribute of another model: `ChangeDetector` rethrows it.
- `NormalizedModelTest`: an accessor that reads another missing column on the model surfaces the exception instead of an unknown property.

Unrelated fixture bug found while testing: `InteractsWithTestCaseLifecycleTest::testLazyDatabaseTraitIsBootedOnceThroughRefreshDatabaseDependency` builds a fixture with no application, and `forgetStaleMigrationState()` calls `$this->app->make('config')` whenever an earlier test in the worker left an in-memory connection in `RefreshDatabaseState`. Give `FoundationLazyDatabaseTraitsTestCaseFixture` the test's application, as the neighboring fixture's `useApplication()` does, and set retained state in the test so it covers that path. That path clears `$inMemoryConnections` and `$inMemoryConnectionConfigurations` and resets `$migrated`, so the test saves all three first and restores them in `finally`.

## 11. Documentation

- `src/docs/eloquent.md`, "Configuring Eloquent Strictness": remove the `preventAccessingMissingAttributes` paragraph and example; "all three" becomes "both"; the callback sentence names two methods. Add a short "Missing Attributes" subsection after it: the rule, the `isset`/`??` exception, virtual accessors, unsaved and just-created models, and that there is no switch.
- Same file, increments and JSON updates: the column must be loaded; name `incrementOrCreate()`, an initial value in `firstOrCreate()`, and `#[Refreshes]`.
- `src/docs/eloquent-mutators.md`, custom casts: `RequiresRetrievedAttribute`, with value-object casts as the case that does not use it.
- `src/docs/eloquent-relationships.md`: select the foreign key and morph type when selecting columns.
- `src/docs/eloquent-collections.md`: key-name helpers resolve an unloaded attribute to `null` (`sum('total')` adds nothing for it, `pluck` keeps the item, `whereNull` matches it); use a closure for a required read.
- `src/docs/authentication.md`: the two Auth rules, next to the `remember_token` paragraph at line 70.
- `src/docs/sentry.md:124` and `:139`: the introduction and the reporter sentence name lazy loading and discarded attributes only.
- `src/docs/nested-set.md:695`: the helpers throw `MissingAttributeException` for an omitted column; `isLeaf` no longer returns `false`. Lines 507, 574, 644 and 828 stay true.
- `src/docs/porting-from-laravel.md`, Database: one paragraph. Remove calls to the three methods; missing attributes always throw on retrieved models; review partial `select()` projections, `create()` followed by `increment()` on a defaulted column, JSON-path writes on models that did not load the column, custom casters (add the marker), user models without `remember_token` or a password, and tests that pass partly filled users to `actingAs()`. Link to the new subsection. Sentry: one sentence on the removed reporter.
- `src/database/DIFFERENCES.md`: one entry for the rule and removed methods, one for the write requirement and `null` counters, one for the marker contract. `src/sentry/DIFFERENCES.md`: the removed reporter. `src/passport/DIFFERENCES.md`: `Client::firstParty()`, `stateless()`, `hasScope()` and `confidential()` require their columns. `src/nested-set/DIFFERENCES.md`: predicates throw.
- `docs/todo.md:58`: drop `preventAccessingMissingAttributes()` and "three checks"; the item now concerns lazy loading and discarded attributes.

## 12. Monorepo (`main`, after the framework change is in the symlinked `0.4` checkout)

- Remove the toggles from the twelve `packages/hypervel/tests/Workflow` files that set the switch.
- `workflow/src/Runtime/LockWorkflowReplacementExecutions.php` `preloadLosers()`: add `subject_type` and `subject_id` to `$columns`. `StartWorkflow.php:2344` reads them and `LockWorkflowAdmissionEntries.php:75` compares them, so today a reentry replaced by a different subject compares against `null`. Add a regression test: a pending execution with an explicit model subject, once-while-running reentry, replaced by a different subject.
- `workflow/src/Runtime/LockWorkflowAdmissionCatalogOwners.php` `lockWorkflow()`: add `draft_version_id`; `PruneWorkflowCatalog.php:740` compares it.
- `tests/Workflow/RerunWorkflowExecutionTest.php:306`: `debounced_at` does not exist. Assert `workflow_debounce_generation` is `null` instead, beside the hash (`StartWorkflow.php:3014` writes both).
- In `CompiledWorkflowDefinitionCache::load()`, check column presence with `array_key_exists()` on one `getAttributes()` result, then read each value through Eloquent. This avoids casting twice via `??`. Reject an omitted status or failed `isSnapshot()` with `notExecutableSnapshot($id, $version->status ?? null)`. Reject missing or null compiled format and checksum before checking the cache. Only read the document on a miss and keep the scoped reread for narrow snapshots.
- In `WorkflowVersionObserver::creating()`, reuse the compiled format, document and checksum across the snapshot checks so validation decodes the document only once.
- Add `RequiresRetrievedAttribute` to the casters that require their named column: `webhooks/src/Casts/AsPayload.php` and the four in `workflow/src/Casts`. `AsWorkflowHttpResponseBody` also reads `artifact_id` and `body_bytes` from `$attributes` with `?? null`, so an inline body loaded without `artifact_id` passes its companion check. Keep that check and make an absent companion column fail it; review the queries that select this cast.
- Search `packages/hypervel`, `packages/hypervel-dev` and `apps/` for user models without a `remember_token` or password column, `create()` followed by `increment()`, and custom casters; apply sections 4, 5 and 8. Run their tests, static analysis and lint, and fix remaining partial reads the same way: select the column, or use `??` where absence is meant.

## 13. Measurement

Get the owner's confirmation that the machine is idle first.

- Add scenarios to `tests/Benchmarks/Eloquent/benchmark.php` and its README table. Probes: `model-isset`, `model-isset-relation`, `model-isset-accessor`, `model-isset-missing`, `model-data-get-missing`. Cast scenarios: `model-isset-missing-cast` (a primitive and an enum cast), `model-isset-virtual-cast` and `model-read-virtual-cast`, each in a repeated form (one instance) and a `-first` form (a fresh instance per call), on a plain model and on one that overrides `castAttribute()`.
- Compare `e8eeeb5db` with the final code using the method in `results.md` (alternating fresh processes, pinned core). Include `toArray()` with loaded null columns on a model that overrides `castAttribute()`. Check `model-read`, `model-read-uuid`, `model-read-casts-first`, `model-read-casts-repeat` and `hydrate-100` for regressions.
- Compare each cast scenario with and without a separate `requiresAttribute` cache entry. Give first reads and repeated reads equal weight and include the memory cost per instance.
- Record a "Missing attribute checks" section in `results.md` with the rejected designs and their figures from this plan.

## Order of work and verification

1. Sections 1 to 5 with their tests, then `./vendor/bin/phpunit --no-progress tests/Database/DatabaseEloquentModelTest.php` and `tests/Database/Eloquent/ModelAttributeShortcutsTest.php`.
2. Sections 6 to 8, one package at a time with its tests (`composer test:parallel -- --processes=4 tests/<Package>`). Run checks one after another, never overlapping.
3. Section 9 with `tests/NestedSet`.
4. Section 10's remaining expectation and fixture changes, then section 11.
5. Section 13, including the cast and serialization controls.
6. `composer analyse`, then one full `composer test:parallel` (the rule reaches every package that reads a model, so focused runs cannot show nothing else broke), `composer lint:fix`, then request code review.
7. Section 12, with its own review before committing to `main`.

Nothing named `preventAccessingMissingAttributes`, `preventsAccessingMissingAttributes`, `handleMissingAttributeViolationUsing`, `missingAttributeViolationReporter` or `MISSING_ATTRIBUTE_ACCESS_SUPPRESSED` may remain outside the three rejecting methods, their test and the docs that describe the removal.
