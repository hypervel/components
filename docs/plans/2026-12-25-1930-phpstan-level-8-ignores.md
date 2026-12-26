# PHPStan Level 8 Sweep: Inline Ignores for the Level Switch

Sites where the code is correct and PHPStan cannot see why. Each gets `// @phpstan-ignore <identifier> (<reason>)` in the commit that sets `level: 8`. See the [plan](2026-12-25-1930-phpstan-level-8.md#inline-ignores-for-the-level-switch) for when a site belongs here.

Paths are relative to `src/`. A count after the method means that many lines in it.

## Collections

| File | Site | Identifier | Reason |
|---|---|---|---|
| `collections/src/Collection.php` | `pop()` | `return.type` | the loop pops no more items than the collection holds |
| `collections/src/functions.php` | `enum_try_from()` | `method.nonObject` | a backed enum always has a backing type |

## Support

| File | Site | Identifier | Reason |
|---|---|---|---|
| `support/src/Optional.php` | `offsetSet()` | `offsetAccess.invalidOffset` | a null offset appends to an ArrayAccess value |
| `support/src/Stringable.php` | `offsetSet()` | `offsetAssign.dimType` | PHP rejects appending to a string |
| `support/src/Testing/Fakes/QueueFake.php` | `pushToConnection()` | `method.nonObject` | a fake that lets jobs through is created with the queue factory |

## Container

| File | Site | Identifier | Reason |
|---|---|---|---|
| `container/src/Container.php` | `resolveClass()` ×2, `resolveVariadicClass()` ×2 | `argument.type` | called only for parameters with a class |
| `container/src/Container.php` | `beforeResolving()`, `resolving()`, `afterResolving()` | add `assign.propertyType` to the existing ignore | a type is always given with its callback |

## Console

| File | Site | Identifier | Reason |
|---|---|---|---|
| `console/src/Command.php` | `configureUsingFluentDefinition()` | `argument.type` | called only when a signature is set |
| `console/src/Command.php` | `resolveCommand()` | `method.nonObject` | a command that calls another by name runs inside a console application |
| `console/src/Commands/ScheduleTestCommand.php` | `handle()` | `argument.type` | only callback events have no command |
| `console/src/Scheduling/Event.php` | `execute()`, `runProcess()` | `argument.type` | only callback events have no command, and they override `execute()` |
| `console/src/Scheduling/Event.php` | `getSummaryForDisplay()` | `return.type` | only callback events have no command, and they override this method |
| `console/src/Scheduling/Schedule.php` | `command()` | `argument.type` | a command without a name fails on `exec()`'s string parameter |

## Database

Three reasons repeat. **No table**: a query without a table fails on `wrapTable()`'s parameter type. **No callback**: a call without a callback fails here. **Just appended**: the line updates the clause the method has just added; where the line already has an ignore, add the identifier to it.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `database/src/Capsule/Manager.php` | `connection()`, `table()`, `schema()` | `method.nonObject` | `setAsGlobal()` sets the instance |
| `database/src/Connection.php` | `handleQueryException()`, `tryAgainIfCausedByLostConnection()` | `argument.type` | a query exception always has a previous exception |
| `database/src/Console/MonitorCommand.php` | `dispatchEvents()` | `argument.type` | only a database with a connection count is reported as busy |
| `database/src/Eloquent/Builder.php` | `findOr()`, `firstOr()` | `callable.nonCallable` | no callback |
| `database/src/Eloquent/Collection.php` | `loadAggregate()`, `fresh()` ×2 | `offsetAccess.invalidOffset` | the model keys were checked above |
| `database/src/Eloquent/Concerns/HasEvents.php` | `fireCustomModelEvent()` | `method.nonObject` | the caller checks that a dispatcher is set |
| `database/src/Eloquent/Concerns/HasRelationships.php` | `invokeRelationAutoloadCallbackFor()` | `argument.type` | callers check that a callback is set |
| `database/src/Eloquent/Concerns/QueriesRelationships.php` | `withAggregate()` | `argument.type` | the existence query always selects a column |
| `database/src/Eloquent/JoinedRelationLoader.php` | `join()` | `argument.type` | the builder sets the columns before joining |
| `database/src/Eloquent/Model.php` | `resolveConnection()` | `method.nonObject` | the database service provider sets the resolver |
| `database/src/Eloquent/Relations/BelongsTo.php` | `addConstraints()`, `addEagerConstraints()` ×2, `constrainArrayBatch()` ×2, `associate()`, `getRelationExistenceQuery()`, `getQualifiedOwnerKeyName()` | `argument.type` | only a morph-to relation loaded before its target type is known has no owner key, and it never reaches this |
| `database/src/Eloquent/Relations/Concerns/ComparesRelatedModels.php` | `compareKeys()` | `argument.type` | same as `BelongsTo` |
| `database/src/Eloquent/Relations/BelongsToMany.php` | `findOr()`, `firstOr()` | `callable.nonCallable` | no callback |
| `database/src/Eloquent/Relations/Concerns/AsPivot.php` | `getTable()` | `return.type` | `setTable()` has just set the table |
| `database/src/Eloquent/Relations/Concerns/InteractsWithPivotTable.php` | `sync()` | `offsetAccess.invalidOffset` | a pivot row always has a related key |
| `database/src/Eloquent/Relations/Concerns/InteractsWithPivotTable.php` | `syncWithPivotValues()` | `array.invalidKey` | a record to sync always has an ID |
| `database/src/Eloquent/Relations/Concerns/InteractsWithPivotTable.php` | `formatRecordsList()` | `offsetAccess.invalidOffset` | a record to sync always has an ID |
| `database/src/Eloquent/Relations/HasOneOrManyThrough.php` | `buildDictionary()` ×2 | `offsetAccess.invalidOffset` | the join excludes rows without a through key |
| `database/src/Eloquent/Relations/HasOneOrManyThrough.php` | `findOr()`, `firstOr()` | `callable.nonCallable` | no callback |
| `database/src/Eloquent/Relations/HasOneThrough.php` | `qualifyOneOfManyJoinWithThroughParentAlias()` | `foreach.nonIterable` | the one-of-many joins were just merged into the query |
| `database/src/Migrations/Migrator.php` | `getSchemaGrammar()` | `return.type` | a driver without a schema grammar fails on the return type |
| `database/src/PdoConnection.php` | `resolvePdo()` | `return.type` | a disconnected connection fails on the return type |
| `database/src/Pool/DatabasePool.php` | `readPoolConfig()` | `return.type` | a read configuration always has at least one record |
| `database/src/Pool/PooledConnection.php` | `dispatchConnectionEstablishedEvent()` | `method.nonObject`, `argument.type` | an event is pending only while a connection is set |
| `database/src/Query/Builder.php` | `joinSub()` | `argument.type`, `offsetAccess.notFound` | just appended |
| `database/src/Query/Builder.php` | `addOrderBindings()`, `forPageBeforeId()`, `forPageAfterId()` | `argument.type` | just appended |
| `database/src/Query/Builder.php` | `markKeysetCondition()` ×2, `addCursorComparisons()` ×2 | `offsetAccess.invalidOffset` | just appended |
| `database/src/Query/Builder.php` | `findOr()` | `callable.nonCallable` | no callback |
| `database/src/Query/Builder.php` | `withoutGroupLimitKeys()` | `offsetAccess.notFound` | called only for a query with a group limit |
| `database/src/Query/Grammars/Grammar.php` | `compileComponents()` ×9 | `argument.type` | the loop checked that the component is set |
| `database/src/Query/Grammars/Grammar.php` | `compileInsert()`, `compileInsertUsing()`, `compileUpdate()`, `compileDelete()`, `compileTruncate()` | `argument.type` | no table |
| `database/src/Query/Grammars/Grammar.php` | `compileUpdateWithJoins()`, `compileDeleteWithJoins()` | `argument.type` | called only for a query with joins |
| `database/src/Query/Grammars/Grammar.php` | `compileHavings()`, `compileUnions()` | `foreach.nonIterable` | called only for a query with that clause |
| `database/src/Query/Grammars/Grammar.php` | `compileUnionAggregate()` | `argument.type` | called only for a query with an aggregate |
| `database/src/Query/Grammars/Grammar.php` | `compileGroupLimit()` ×2 | `offsetAccess.notFound` | called only for a query with a group limit |
| `database/src/Query/Grammars/MySqlGrammar.php` | `compileLegacyGroupLimit()` ×3 | `offsetAccess.notFound` | called only for a query with a group limit |
| `database/src/Query/Grammars/PostgresGrammar.php` | `compileUpdateFrom()`, `compileUpdateWithJoinsOrLimit()`, `compileDeleteWithJoinsOrLimit()`, `compileTruncate()` | `argument.type` | no table |
| `database/src/Query/Grammars/PostgresGrammar.php` | `compileUpdateJoinWheres()` | `foreach.nonIterable` | called only for a query with joins |
| `database/src/Query/Grammars/SQLiteGrammar.php` | `compileUpdateWithJoinsOrLimit()`, `compileDeleteWithJoinsOrLimit()`, `compileTruncate()` | `argument.type` | no table |
| `database/src/Schema/Blueprint.php` | `__construct()` | `assign.propertyType` | the connection's schema builder sets the grammar first |
| `database/src/Schema/Blueprint.php` | `getState()` | `return.type` | the SQLite grammar reads the state only for an alter command, which is created with it |
| `database/src/Schema/Builder.php` | `__construct()` | `assign.propertyType` | the connection's schema builder sets the grammar first |
| `database/src/Schema/Grammars/MySqlGrammar.php`, `PostgresGrammar.php` | `compileForeign()` | `return.type` | the base grammar always returns SQL |
| `database/src/Schema/Grammars/SQLiteGrammar.php` | `compileViews()` | `argument.type` | SQLiteBuilder compiles one schema name at a time |
| `database/src/Schema/PostgresSchemaState.php` | `getMigrationTable()` ×2 | `argument.type` | called only when the migration table exists, so its name and schema are known |

## ClickHouse

| File | Site | Identifier | Reason |
|---|---|---|---|
| `clickhouse/src/Client/ChunkStream.php` | `pop()` ×3 | `method.nonObject` | iteration stops before `close()` releases the channel |
| `clickhouse/src/Client/ChunkStream.php` | `supplyUpload()` | `argument.type` | the producer asks for an upload only when the stream has one |
| `clickhouse/src/Client/Stream.php` | `iterate()` | `callable.nonCallable` | only the first iteration runs the factory and closing prevents iteration |
| `clickhouse/src/Connection.php` | `newLeasedConnection()`, `transport()` | `property.nonObject` | a physical connection has a selector until it is disconnected, and callers reconnect it first |
| `clickhouse/src/Connection.php` | `transport()` ×2 | `method.nonObject` | same as above |
| `clickhouse/src/Connection.php` | `executeQuery()` | `argument.type` | the producer gets a reader or the local upload |
| `clickhouse/src/Connection.php` | `executeQuery()` | `method.nonObject` | the packets end only after the producer set the transport |
| `clickhouse/src/Query/Builder.php` | `addSetOperation()` | `argument.type` | just appended; add to the existing ignore |
| `clickhouse/src/Query/Builder.php` | `whereGlobalIn()` | `offsetAccess.invalidOffset` | just appended; add to the existing ignore |
| `clickhouse/src/Query/Builder.php` | `orderByWithFill()` | `argument.type` | just appended |
| `clickhouse/src/Query/Grammar.php` | `compileTruncate()`, `compileInsertFormat()`, `compileMutation()` | `argument.type` | no table |
| `clickhouse/src/Query/Grammar.php` | `compileUnions()` | `foreach.nonIterable` | called only for a query with unions |

## NestedSet

No class in `src/` uses `HasNode`, so only a run with a temporary consumer reports this line.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `nested-set/src/HasNode.php` | `moveNode()` | `argument.type` | the node's bounds and depth were just reloaded from columns that are not nullable |

## Redis

| File | Site | Identifier | Reason |
|---|---|---|---|
| `redis/src/RedisProxy.php` | `withConnection()`, `withPinnedConnection()` | `return.type` | a failed callback is rethrown before the return |

## Bus

| File | Site | Identifier | Reason |
|---|---|---|---|
| `bus/src/Dispatcher.php` | `dispatchToQueue()` | `argument.type` | the bus service provider sets the queue resolver |

## Queue

A console option given without a value is null. Where the reason says so, it fails on the parameter type of the call that receives it.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `queue/src/Capsule/Manager.php` | `connection()`, `push()`, `bulk()`, `later()` | `method.nonObject` | `setAsGlobal()` sets the instance |
| `queue/src/Concerns/EnqueuesPreparedBatches.php` | `enqueueBulk()` | `argument.type` | jobs are deferred only when a transaction manager exists |
| `queue/src/Console/ListenCommand.php` | `gatherOptions()` | `argument.type` | a name option without a value fails on the parameter type |
| `queue/src/Console/WorkCommand.php` | `runWorker()` | `argument.type` | a name option without a value fails on the parameter type |
| `queue/src/Console/RetryCommand.php` | `getJobIds()` | `argument.type` | a range option without a value fails on `preg_match()`'s parameter type |
| `queue/src/DatabaseQueue.php` | `pop()` | `argument.type` | the selected record is cloned from the job record checked above |
| `queue/src/Outbox/DatabaseOutboxRepository.php` | `settle()` | `method.nonObject` | a validated result leaves messages unsettled only when it has a failure |

## Cache

| File | Site | Identifier | Reason |
|---|---|---|---|
| `cache/src/Redis/Operations/AnyTag/GetTagItems.php` | `readMembers()` | `method.nonObject` | a connection given to the callback is connected |

## Horizon

| File | Site | Identifier | Reason |
|---|---|---|---|
| `horizon/src/Console/PurgeCommand.php` | `handle()` | `argument.type` | a signal option without a value fails on `constant()`'s parameter type |
| `horizon/src/Console/SupervisorCommand.php` | `supervisorOptions()` | `argument.type` | a workers-name option without a value fails on the parameter type |
| `horizon/src/JobPayload.php` | `offsetSet()` | `offsetAccess.invalidOffset` | a payload is not appended to |
| `horizon/src/QueueCommandString.php` | `toSupervisorOptionsString()` | `argument.type` | only the supervisor process has no strategy, and it builds worker commands |
| `horizon/src/Repositories/RedisJobRepository.php` | `updateRetryInformationOnParent()` | `argument.type` | called only for a retry |
| `horizon/src/Repositories/RedisJobRepository.php` | `updateRetries()` ×2 | `method.nonObject` | a connection given to the callback is connected |
| `horizon/src/WorkerProcess.php` | `restart()` | `argument.type` | a process is restarted only after it was started |

## Auth

| File | Site | Identifier | Reason |
|---|---|---|---|
| `auth/src/Passwords/CacheTokenRepository.php` | `tokenExpired()`, `tokenRecentlyCreated()` | `method.nonObject` | Carbon throws for a date that does not match the format unless strict mode is off |
| `auth/src/SessionGuard.php` | `rehashUserPasswordForDeviceLogout()` | `method.nonObject`, `argument.type` (one line each) | the caller checks that a user is authenticated |

## Session

| File | Site | Identifier | Reason |
|---|---|---|---|
| `session/src/DatabaseSessionHandler.php`, `RedisSessionHandler.php` | `ipAddress()`, `userAgent()` | `method.nonObject` | called only when a container is set |

## Sanctum

| File | Site | Identifier | Reason |
|---|---|---|---|
| `sanctum/src/Http/Middleware/EnsureFrontendRequestsAreStateful.php` | `fromFrontend()` | `argument.type` | the host is read whenever the placeholder is among the domains |

## Fortify

No class in `src/` uses `InteractsWithTwoFactorState`, so only a run with a temporary consumer reports its lines.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `fortify/src/Http/Controllers/VerifyEmailController.php` | `__invoke()` ×3 | `method.nonObject` ×2, `argument.type` | Fortify's verification routes require authentication |
| `fortify/src/Http/Controllers/EmailVerificationNotificationController.php` | `store()` ×2 | `method.nonObject` | Fortify's verification routes require authentication |
| `fortify/src/Http/Controllers/EmailVerificationPromptController.php` | `__invoke()` | `method.nonObject` | Fortify's verification routes require authentication |
| `fortify/src/InteractsWithTwoFactorState.php` | `ensureStateIsValid()` ×2 | `method.nonObject`, `argument.type` | the two-factor settings request comes from an authenticated user |
| `fortify/src/InteractsWithTwoFactorState.php` | `hasJustBegunConfirmingTwoFactorAuthentication()` ×2, `neverFinishedConfirmingTwoFactorAuthentication()` | `property.nonObject` | the two-factor settings request comes from an authenticated user |

## OIDC

| File | Site | Identifier | Reason |
|---|---|---|---|
| `oidc/database/factories/ClientSessionFactory.php` | `definition()` ×2 | `method.nonObject` | the package's factories need Faker |
| `oidc/src/AuthenticationContext.php` | `recordAuthentication()` | `argument.type` | called after the guard authenticated a user |

## Permission

| File | Site | Identifier | Reason |
|---|---|---|---|
| `permission/src/Models/Permission.php`, `Role.php` | `__construct()` | `assign.propertyType` | a role or permission always has a primary key |
| `permission/src/Models/Permission.php`, `Role.php` | `users()` | `argument.type` | a guard without a user model fails on the parameter type |
| `permission/src/Traits/HasAssignedModels.php` | `resolveDefaultModelClass()` | `return.type` | a guard without a user model fails on the return type |
| `permission/src/PermissionRegistrar.php` | `permissionCatalog()` | `method.nonObject` | the database service provider sets the resolver |
| `permission/src/PermissionRegistrar.php` | `newCatalogModelPrototype()` | `argument.type` | a default connection is configured |

## Passport

**Signed in**: Passport's approval routes require authentication.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `passport/database/factories/ClientFactory.php` | `definition()` ×2 | `method.nonObject` | the package's factories need Faker |
| `passport/database/factories/ConsentFactory.php` | `definition()` | `method.nonObject` | the package's factories need Faker |
| `passport/src/Bridge/AccessToken.php` | `convertToJWT()` | `argument.type` | a token is signed after it was saved |
| `passport/src/Bridge/BearerRequestFactory.php` | `make()` | `argument.type` | a received header has a string value |
| `passport/src/Bridge/PersonalAccessGrant.php` | `respondToAccessTokenRequest()` ×2 | `argument.type` | a missing personal access client throws instead of returning null |
| `passport/src/Bridge/PersonalAccessGrant.php` | `respondToAccessTokenRequest()` ×2 | `method.nonObject`, `property.nonObject` | a grant responds inside a token issuance |
| `passport/src/Bridge/RefreshTokenRepository.php` | `getNewRefreshToken()` | `argument.type` | a refresh token is issued after its access token |
| `passport/src/ClientRepository.php` | `findResolved()` | `argument.type`, `callable.nonCallable` (one line each) | called only for an identifier the resolver handles |
| `passport/src/Console/ClientCommand.php` | `createPersonalAccessClient()`, `createClientCredentialsClient()`, `createDeviceCodeClient()`, `createAuthCodeClient()` | `argument.type` | `handle()` asks for a name when the option is missing |
| `passport/src/Http/Controllers/ApproveAuthorizationController.php` | `approve()` | `argument.type` | signed in |
| `passport/src/Http/Controllers/ApproveDeviceAuthorizationController.php` | `__invoke()` | `argument.type` | signed in |
| `passport/src/Http/Controllers/ApproveDeviceAuthorizationController.php`, `DenyDeviceAuthorizationController.php` | `__invoke()` | `argument.type` | the device code was saved with the approving user |
| `passport/src/Http/Controllers/AuthorizationController.php` | `respondToAuthorization()` | `argument.type` | a pending authorization with a user was resumed by its token |
| `passport/src/Http/Controllers/ClientRegistrationController.php` | `store()` | `argument.type` | a client registered with a scope has scopes |
| `passport/src/Http/Controllers/DeviceAuthorizationController.php` | `__invoke()` ×2 | `method.nonObject`, `argument.type` | signed in |
| `passport/src/Http/Controllers/TransientTokenController.php` | `refresh()` | `method.nonObject` | signed in |
| `passport/src/Http/Controllers/TransientTokenController.php` | `refresh()` | `argument.type` | a started session has a token |
| `passport/src/Http/Middleware/CreateFreshApiToken.php` | `handle()` | `method.nonObject` | `shouldReceiveFreshToken()` checked that the guard has a user |
| `passport/src/Http/Middleware/CreateFreshApiToken.php` | `handle()` | `argument.type` | a started session has a token |
| `passport/src/Http/Responses/AuthorizationResponse.php` | `success()` | add a second `argument.type` to the existing ignore | League's redirect always has a Location header |
| `passport/src/JwkValidator.php` | `validate()` | `method.nonObject` | `permits()` admits only key types and curves the parser supports |
| `passport/src/ServerFactory.php` | `defaultEntry()` | `return.type` | another load set the entry, or the previous one is kept |

## Routing

**Dispatch**: the router gives a route its container before it is dispatched. **Compiled**: the route is compiled before this runs (`Route::matches()` and `Route::bind()` compile it first).

| File | Site | Identifier | Reason |
|---|---|---|---|
| `routing/src/AbstractRouteCollection.php` | `compile()` | `offsetAccess.invalidOffset` | every route was given a name while the Symfony collection was built |
| `routing/src/AbstractRouteCollection.php` | `addToSymfonyRoutesCollection()` | `argument.type` | the route was just given a name |
| `routing/src/Console/ControllerMakeCommand.php` | `buildParentReplacements()`, `buildModelReplacements()` | `argument.type` | called only when the option has a value |
| `routing/src/Matching/HostValidator.php`, `UriValidator.php` | `matches()` | `method.nonObject` | compiled |
| `routing/src/Middleware/SubstituteBindings.php` | `handle()` ×3 | `argument.type` ×2, `method.nonObject` | route middleware runs for a matched route |
| `routing/src/RedirectController.php` | `__invoke()` | `method.nonObject` | a controller runs for a matched route |
| `routing/src/RedirectController.php` | `__invoke()` | `method.nonObject` | compiled |
| `routing/src/ResolvesRouteDependencies.php` | `resolveDependencies()`, `transformDependency()`, `resolveClassParameter()` | `method.nonObject` | dispatch (reported for `Route` only) |
| `routing/src/Route.php` | `callableDispatcher()`, `getController()` ×4, `gatherMiddleware()` | `method.nonObject` | dispatch |
| `routing/src/Route.php` | `controllerDispatcher()` ×3 | `method.nonObject` ×2, `argument.type` | dispatch |
| `routing/src/Route.php` | `where()` | `assign.propertyType` | a parameter named as a string comes with its expression |
| `routing/src/Route.php` | `addGroupNamespaceToStringUses()` | `method.nonObject` | the router gives a route its router when it is created |
| `routing/src/RouteParameterBinder.php` | `parameters()`, `bindPathParameters()` | `method.nonObject` | compiled |
| `routing/src/RouteParameterBinder.php` | `bindHostParameters()` | `method.nonObject`, `argument.type` (same line) | compiled, and the caller checked that the route has a host pattern |
| `routing/src/RouteUrlGenerator.php` | `formatParameters()` | `argument.type` | a parameter without a default loaded the optional names above |
| `routing/src/Router.php` | `mergeWithLastGroup()` | `argument.type` | callers check that a group is open |
| `routing/src/Router.php` | `respondWithRoute()` ×3 | `method.nonObject` ×2, `argument.type` | a route responds within a request |
| `routing/src/Router.php` | `input()` | `method.nonObject` | called while a route handles the request |
| `routing/src/UrlGenerator.php` | `signedRoute()`, `hasCorrectSignature()` | `argument.type` | the routing service provider sets the key resolver |

## HTTP

**Has items**: only a collection of a missing value has no items, and it is never serialized.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `http/src/Client/CurlStreamingSink.php` | `resume()` | `argument.type` | the sink pauses only while it has a handle |
| `http/src/Client/PendingRequest.php` | `dispatchRequestSendingEvent()` | `argument.type` | called right after the request was built |
| `http/src/Concerns/InteractsWithFlashData.php` | `old()` | `argument.type` | a model default is given with a key |
| `http/src/RedirectResponse.php` | `with()`, `withInput()` ×2, `onlyInput()`, `exceptInput()`, `withErrors()` ×2, `enforceSameOrigin()` | `method.nonObject` | the redirector gives the response its session and request |
| `http/src/Request.php` | `offsetSet()` | `argument.type` | an input is not appended to |
| `http/src/Resources/CollectsResources.php` | `getIterator()` | `method.nonObject` | has items |
| `http/src/Resources/Json/ResourceCollection.php` | `count()`, `toArray()` ×4 | `method.nonObject` ×4, `classConstant.nonObject` | has items |
| `http/src/Resources/JsonApi/AnonymousResourceCollection.php` | `toAttributes()` ×2, `loadMissingRequestedRelationships()` ×3, `resolveIncludedResources()` | `method.nonObject` ×4, `argument.type` ×2 | has items |
| `http/src/Resources/JsonApi/Concerns/ResolvesJsonApiElements.php` | `loadMissingRequestedRelationships()` | `method.nonObject` | a group has at least one model |
| `http/src/Resources/JsonApi/Concerns/ResolvesJsonApiElements.php` | `resolveIncludedResourceObjects()` | `argument.type` | the relationships were collected above |
| `http/src/ResponseTrait.php` | `header()`, `withHeaders()` | `argument.type` | Symfony stores a null header value as given |

## View

| File | Site | Identifier | Reason |
|---|---|---|---|
| `view/src/Compilers/Concerns/CompilesEchos.php` | `stringable()` | `assign.propertyType` | a class name comes with its handler |
| `view/src/ComponentAttributeBag.php` | `offsetSet()` | `offsetAccess.invalidOffset` | an attribute is not appended to |
| `view/src/Concerns/ManagesComponents.php` | `endSlot()` | `offsetAccess.nonArray` | a slot was started |
| `view/src/DynamicComponent.php` | `bindings()` | `method.nonObject` | the component's attributes are set before it renders |
| `view/src/View.php` | `offsetSet()` | `argument.type` | a view value is not appended to |

## Validation

**Container**: rules that need the container run through the factory, which sets it. **Validator**: the validator sets itself on the rule before validating.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `validation/src/Concerns/FormatsMessages.php` | `callClassBasedReplacer()` | `method.nonObject` | container |
| `validation/src/Concerns/ValidatesAttributes.php` | `validateCurrentPassword()` ×2, `validateEmail()` | `method.nonObject` | container |
| `validation/src/Concerns/ValidatesAttributes.php` | `validateCurrentPassword()` | `method.nonObject` | `guest()` was checked above |
| `validation/src/InvokableValidationRule.php` | `passes()` ×2 | `method.nonObject`, `argument.type` | validator |
| `validation/src/PlanExecutor.php` | `executeCompiledPlans()` ×2, `executeDelegatedPlans()` | `method.nonObject` | validation starts by creating the message bag |
| `validation/src/Rules/AnyOf.php`, `Email.php`, `Password.php` | `passes()` ×2 each | `property.nonObject` | validator |
| `validation/src/Rules/AnyOf.php`, `Can.php`, `Enum.php` | `message()` | `method.nonObject` | validator |
| `validation/src/Rules/File.php` | `passes()` ×3 | `property.nonObject` ×2, `argument.type` | validator |
| `validation/src/Validator.php` | `passes()`, `hasNotFailedPreviousRuleIfPresenceRule()`, `validateUsingCustomRule()`, `shouldStopValidating()` | `method.nonObject` | validation starts by creating the message bag |
| `validation/src/Validator.php` | `callClassBasedExtension()` | `method.nonObject` | container |

## Foundation

| File | Site | Identifier | Reason |
|---|---|---|---|
| `foundation/src/Auth/EmailVerificationRequest.php` | `fulfill()` ×3 | `method.nonObject` ×2, `argument.type` | the request was authorized, so it has a user |
| `foundation/src/Bootstrap/HandleExceptions.php` | `handleException()`, `getExceptionHandler()` | `method.nonObject` | the handlers are registered after `bootstrap()` sets the application |
| `foundation/src/Bootstrap/HandleExceptions.php` | `flushHandlersState()` | `argument.type` | PHPUnit's handler is enabled only inside a test, which passes itself |
| `foundation/src/Bootstrap/LoadEnvironmentVariables.php` | `bootstrap()` | `argument.type` | an application that loads its environment has a base path |
| `foundation/src/Console/BroadcastingInstallCommand.php` | `installDriverPackages()` | `offsetAccess.invalidOffset` | `handle()` resolves the driver first |
| `foundation/src/Console/ClosureCommand.php` | `handle()` | `argument.type` | an anonymous closure can be bound to its command |
| `foundation/src/Console/ClosureCommand.php` | `schedule()` | `argument.type` | the constructor sets the name from the signature |
| `foundation/src/Console/ConfigCacheCommand.php`, `RouteCacheCommand.php` | cleanup `throw` | `throw.notThrowable` | a failure that differs from the original came from cleanup |
| `foundation/src/Console/DevCommand.php` | `handle()` | `method.nonObject` | a command runs inside a console application |
| `foundation/src/Console/VendorPublishCommand.php` | `ensureMigrationNameIsUpToDate()` | `method.nonObject` | `handle()` sets the time before publishing |
| `foundation/src/DevCommands.php` | `fillInEmptyColors()` | `return.type` | the loop gave every command a color |
| `foundation/src/Http/Concerns/HasCasts.php` | `asDateTime()` | `return.type` | Carbon throws for a date that does not match the format unless strict mode is off |
| `foundation/src/Http/FormRequest.php` | `safe()`, `validated()` | `method.nonObject` | the request is validated when it is resolved |
| `foundation/src/Http/HtmlDumper.php` | `dumpWithSource()` | `argument.type` | the dumper is created with its output stream |
| `foundation/src/Testing/Concerns/InteractsWithAuthentication.php` | `hasCredentials()` ×2 | `method.nonObject` | credentials are asserted against a guard that has a provider |
| `foundation/src/Testing/Concerns/InteractsWithDatabase.php` | `assertDatabaseCount()` | `argument.type` | a single table is given with its count |
| `foundation/src/Testing/Concerns/InteractsWithDatabase.php` | `assertSoftDeleted()`, `assertNotSoftDeleted()` | `argument.type` | a null column name fails on the constraint's parameter type |
| `foundation/src/Testing/Concerns/InteractsWithMeilisearch.php` | `cleanupMeilisearchIndexes()` ×2 | `argument.type` | an index returned by the server has a UID (no source class uses this trait) |
| `foundation/src/Testing/Concerns/InteractsWithMeilisearch.php` | `waitForMeilisearchTask()` | `method.nonObject` | tasks are awaited while the client is set (no source class uses this trait) |
| `foundation/src/Testing/DatabaseTransactionsManager.php` | `beginTransactions()` | `assign.propertyType` | the connection has just begun a transaction |
| `foundation/src/Testing/WithFaker.php` | `faker()` | `return.type` | `setUpFaker()` creates the generator |

## Testing

| File | Site | Identifier | Reason |
|---|---|---|---|
| `testing/src/TestResponse.php` | `assertCookieExpired()`, `assertCookieNotExpired()` | `method.nonObject` | the cookie was asserted present above |
| `testing/src/TestResponse.php` | `getCookie()` | `argument.type` | a cookie being decrypted has a value |

## Testbench

| File | Site | Identifier | Reason |
|---|---|---|---|
| `testbench/src/Bootstrap/HandleExceptions.php` | `ensureDeprecationLoggerIsConfigured()` | `method.nonObject` | deprecations are logged after `bootstrap()` sets the application |

## AI

| File | Site | Identifier | Reason |
|---|---|---|---|
| `ai/src/Gateway/FakeTextGateway.php` | `nextStep()` | `argument.type` | a user message is created with content |
| `ai/src/Gateway/RunContext.php` | `recordApprovalResult()` | `method.nonObject` | a claim is taken from the approval store |
| `ai/src/Gateway/TextGenerationLoop.php` | `stepCompleted()`, `stepFailed()` | `argument.type`, `property.nonObject` (same line) | an attempt records its step and start time |
| `ai/src/Gateway/TextGenerationLoop.php` | `resolvedToolResult()` | `argument.type` | `resolveToolCalls()` throws for a missing tool unless one of the arms above handles it |
| `ai/src/Middleware/RememberConversation.php` | `handle()` | `method.nonObject` | the response is alive while its stream runs |
| `ai/src/Promptable.php` | `streamPrompt()` ×2 | `method.nonObject` | the response is alive while its stream runs |
| `ai/src/Providers/Provider.php` | `formatProviderAndModelList()` | `argument.type` | a provider listed without a model is named |
| `ai/src/Storage/DatabaseConversationStore.php` | `pausedRowFor()` | `method.nonObject` | a resume without a claim carries decisions |
| `ai/src/Storage/DatabaseConversationStore.php` | `contentFor()` | `offsetAccess.notFound` | the previous chunk is not empty |
| `ai/src/StructuredAnonymousAgent.php` | `schema()` | `argument.type` | `agent()` creates a structured agent only when a schema is given |
| `ai/src/Support/ConversationPartition.php` | `current()` | `argument.type` | a partition column is set together with its resolver |
| `ai/src/Tools/SimilaritySearch.php` | `search()` | `callable.nonCallable` | a tool created without a callback overrides `search()` |

## MCP

| File | Site | Identifier | Reason |
|---|---|---|---|
| `mcp/src/Server/Middleware/ValidateOrigin.php` | `handle()` | `argument.type` | a received header has a string value |
| `mcp/src/Server/Transport/HttpTransport.php` | `run()` | `callable.nonCallable` | the stream is released only after it ran |
| `mcp/src/Server/Transport/HttpTransport.php` | `drainMessages()` | `foreach.nonIterable` | messages are drained only while the stream buffers them |

## Inertia

| File | Site | Identifier | Reason |
|---|---|---|---|
| `inertia/src/Controller.php` | `__invoke()` | `property.nonObject` | a controller runs for a matched route |
| `inertia/src/Middleware.php` | `redirectHasFragment()` | `argument.type` | `HeaderBag::get()` with a string default returns null only for a header set to null |
| `inertia/src/Middleware/EnsureDeferredCallbacksRun.php` | `handle()` | `method.nonObject` | the index is below the collection's count |
| `inertia/src/PropsResolver.php` | `matchesOnly()`, `leadsToOnly()`, `matchesExcept()` | `foreach.nonIterable` | callers check that the filter is set |

## Scout

| File | Site | Identifier | Reason |
|---|---|---|---|
| `scout/src/Engines/Concerns/PerformsDatabaseVectorSearch.php` | `fuseSearchResults()` ×2 | `offsetAccess.notFound` | called only for a hybrid search |

## YAML

| File | Site | Identifier | Reason |
|---|---|---|---|
| `yaml/src/Cst/Parser.php` | `scalar()`, `flowCollection()`: `takeKeyProperties()` | `argument.type` | a scalar or flow collection on the stack has a parent |
| `yaml/src/Cst/Parser.php` | `flowCollection()` | `property.nonObject` | a block collection on the stack has an item |
| `yaml/src/Nodes/ConversionContext.php` | `resolve()` | `return.type` | collecting the aliases throws for one without a target |
| `yaml/src/Nodes/KeyComparator.php` | `compare()` | `argument.type` | the sequences were found to have the same length |
| `yaml/src/Nodes/VisitContext.php` | `walk()` | `argument.type` | the index is below the sequence's count |
| `yaml/src/Parsing/Composer.php` | `checkLineBreaks()` | `offsetAccess.nonArray` | a composed document has its range |
| `yaml/src/Yaml.php` | `parseDocument()` | `offsetAccess.notFound` ×2 (same line) | a composed document has its range |

## SDK Generator

**Kind**: a conversion's kind says which part of its node is set, so an enum conversion has an enum and an external one has a mapping. **Enum class**: a class is declared for every backed enum. **Unmapped**: a path compiled from a root without a mapped type has a schema. **Operation**: the patch operation says whether a value and an expected value are set.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `sdk-generator/src/Generation/ArtifactGenerator.php` | `generate()` | `argument.type` | a class of the enum kind has an enum shape |
| `sdk-generator/src/Generation/ArtifactGenerator.php` | `generate()` | `argument.type` | only a backed enum has a class, and the enum generator returns an artifact for one |
| `sdk-generator/src/Generation/Artifacts/AuthenticationGenerator.php` | `generate()` | `property.nonObject` | only the public requirement has no source, and it was skipped above |
| `sdk-generator/src/Generation/Artifacts/DataGenerator.php` | `tagDefaults()` | `property.nonObject` | enum class |
| `sdk-generator/src/Generation/Artifacts/PaginationGenerator.php` | `__construct()`, `control()` | `argument.type` | unmapped |
| `sdk-generator/src/Generation/Artifacts/PaginationGenerator.php` | `generate()` | `property.nonObject` | a paginated response has a status, so it was declared |
| `sdk-generator/src/Generation/FormCompiler.php` | `compile()` | `argument.type` | a Swagger form parameter is its own schema |
| `sdk-generator/src/Generation/ModelCompiler.php` | `nonSchemaTargets()` | `property.nonObject` | a request body's media is selected with its content |
| `sdk-generator/src/Generation/PaginationCompiler.php` | `response()` ×3 | `argument.type` ×2, `property.nonObject` ×3 (same line) | unmapped |
| `sdk-generator/src/Generation/PaginationCompiler.php` | `links()` | `argument.type` | unmapped |
| `sdk-generator/src/Generation/ParameterCompiler.php` | `compile()` | `property.nonObject` | a parameter without a style has a media type |
| `sdk-generator/src/Generation/PhpTypeResolver.php` | `__construct()` | `property.nonObject` | enum class |
| `sdk-generator/src/Generation/SchemaClassRegistry.php` | `sameFormValues()` | `property.nonObject` | forms with the same signature have the same fields |
| `sdk-generator/src/OpenApi/SchemaResolver.php` | `presenceGroup()` | `property.nonObject`, `method.nonObject` (same line) | a branch's required names come from its `required` array |
| `sdk-generator/src/OpenApi/SourcePatch.php` | `apply()` | `return.type` | operation |
| `sdk-generator/src/OpenApi/SourcePatch.php` | `update()` ×2 | `method.nonObject`, `argument.type` | operation |
| `sdk-generator/src/OpenApi/SourcePatch.php` | `checkExpected()` | `argument.type` | operation |
| `sdk-generator/src/Output/Manifest.php` | `fromModel()` | `property.nonObject` | a loaded document declares one of the two versions |
| `sdk-generator/src/Rendering/ScalarRenderer.php` | `hydrate()` | `argument.type` | kind |
| `sdk-generator/src/Rendering/ScalarRenderer.php` | `serialize()`, `hydrateEnum()` ×2 | `property.nonObject` | kind |
| `sdk-generator/src/Rendering/ValueRenderer.php` | `serializeProperty()` | `property.nonObject` | enum class |
| `sdk-generator/src/Rendering/ValueRenderer.php` | `serializeProperty()`, `tagCheck()` | `property.nonObject` | kind |
| `sdk-generator/src/Rendering/ValueRenderer.php` | `tagCheck()` | `property.nonObject`, `method.nonObject` (same line) | kind |

## Data

| File | Site | Identifier | Reason |
|---|---|---|---|
| `data/src/Support/Validation/DataValidationCompiler.php` | `propertyRules()` | `argument.type` | a context is created whenever inferrers are configured |
| `data/src/Support/Validation/DataValidationCompiler.php` | `resolveFieldReference()` | `argument.type` | a data object or collection type names its data class |

## Telescope

`RequestWatcher`'s request and response lines wait for the HTTP server event change (see the plan).

| File | Site | Identifier | Reason |
|---|---|---|---|
| `telescope/database/factories/EntryModelFactory.php` | `definition()` ×4 | `method.nonObject` | the package's factories need Faker |
| `telescope/src/Storage/DatabaseEntriesRepository.php` | `storeExceptions()` ×2 | `argument.type`, `property.nonObject` | a group has at least one entry |
| `telescope/src/Storage/DatabaseEntriesRepository.php` | `isMonitoring()` | `argument.type` | the tags were just loaded |
| `telescope/src/Telescope.php` | `record()` | `argument.type` | `hasUser()` checked that the guard has a user |
| `telescope/src/Telescope.php` | `getOrCreateRecordingState()` | `argument.type` | entries are recorded only after `start()` set the store |
| `telescope/src/Watchers/DumpWatcher.php` | `register()` | `argument.type` | the dumper returns its output when asked to |

## Prompts

**Highlighted**: this prompt always highlights an option.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `prompts/src/Concerns/TypedValue.php` | `findWordStartBeforeCursor()` ×2 | `method.nonObject` | the root locale always has a word iterator |
| `prompts/src/DataTablePrompt.php` | `naturalColumnMetrics()` | `argument.type` | the formatter returns a string for a string |
| `prompts/src/MultiSearchPrompt.php` | `toggleHighlighted()` ×3 | `offsetAccess.invalidOffset`, `offsetAccess.notFound` ×2, `argument.type` | called only while an option is highlighted, after rendering loaded the matches |
| `prompts/src/SelectPrompt.php` | `highlightedValue()` ×2, `label()` | `offsetAccess.invalidOffset` | highlighted |
| `prompts/src/Task.php` | `renderInCoroutine()` | `return.type` | a callback that did not fail returned its result |
| `prompts/src/Terminal.php` | `foregroundColor()`, `backgroundColor()` | `return.type` | `queryColors()` sets both colors |
| `prompts/src/Themes/Default/DataTableRenderer.php` | `renderDataRows()` | `offsetAccess.invalidOffset` | highlighted |
| `prompts/src/Themes/Default/SearchPromptRenderer.php`, `SelectPromptRenderer.php` | `__invoke()` | `argument.type` | a submitted prompt has a selected option |
| `prompts/src/TimeBasedPrompt.php` | `commitSegment()` | `argument.type` | a segment without an error has a date |

## Sentry

| File | Site | Identifier | Reason |
|---|---|---|---|
| `sentry/src/Console/TestCommand.php` | `sendTestEvent()` | `argument.type` | the command is named by its signature |
| `sentry/src/Features/ConsoleSchedulingIntegration.php` | `createCheckIn()` | `method.nonObject` | the Sentry hub is created with a client |
| `sentry/src/Features/QueueIntegration.php` | `handleJobProcessedQueueEvent()` | `offsetAccess.notFound` | a processed job pushed its frame when it started |
| `sentry/src/Features/QueueIntegration.php` | `collectPayloadArguments()` | `argument.type` | the data collection options above come from these options |
| `sentry/src/Http/HypervelRequestFetcher.php` | `fetchRequest()` | `argument.type` | PSR-7 rejects a null header value and the catch skips it |
| `sentry/src/Profiling/TransactionSampler.php` | `sample()` | `method.nonObject` ×2 (same line) | the profiler flushes after every sample, so the log has an entry |
| `sentry/src/SentryServiceProvider.php` | `configureAndRegisterClient()` | `method.nonObject` | the Sentry hub is created with a client |
| `sentry/src/Tracing/Middleware.php` | `startTransaction()` ×2 | `argument.type` | `HeaderBag::get()` with a string default returns null only for a header set to null |
| `sentry/src/Tracing/Middleware.php` | `collectResponseData()` | `argument.type` | the collector joins the values, and a response has no Referer header for it to parse |

## Pennant

| File | Site | Identifier | Reason |
|---|---|---|---|
| `pennant/src/Drivers/Decorator.php` | `trackTransaction()` | `argument.type` | an applicable transaction was found above |
| `pennant/src/Drivers/StoredValueCache.php` | `read()` ×2, `publish()` | `method.nonObject` | callers check `storesValues()` first |

## Tenancy

| File | Site | Identifier | Reason |
|---|---|---|---|
| `tenancy/src/Database/Archive/TenantArchiveFileTransfer.php` | `capture()` | `argument.type` | the size was resolved above |
| `tenancy/src/Database/Export/TenantExportQuery.php` | `rows()` ×2 | `argument.type` | a full page is not empty |
| `tenancy/src/Database/Export/TenantExporter.php` | `produceDataset()` | `argument.type` | a chunk has a file or its contents |
| `tenancy/src/Database/Purge/TenantPurger.php` | `discardDatasets()` | `argument.type` | a shell being discarded has its manifest hash |
| `tenancy/src/Database/Purge/TenantPurger.php` | `saveDiscardProgress()` | `arrayUnpacking.nonIterable` | a shell with datasets or cleaners to discard has a finalization record |

## Wayfinder

| File | Site | Identifier | Reason |
|---|---|---|---|
| `wayfinder/src/GenerateCommand.php` | `writeControllerFile()` ×6 | `method.nonObject` ×5, `argument.type` | a group has at least one route |
| `wayfinder/src/Route.php` | `namedMethod()` | `argument.type` | only named routes are written to a named file |
| `wayfinder/src/Route.php` | `controller()` | `argument.type` | a controller route that is not invokable has a controller class |

## Workbench

**Signed in**: Workbench's account routes require authentication.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `workbench/src/Http/Controllers/Auth/ConfirmablePasswordController.php` | `store()` | `property.nonObject` | signed in |
| `workbench/src/Http/Controllers/Auth/EmailVerificationNotificationController.php` | `store()` ×2 | `method.nonObject` | signed in |
| `workbench/src/Http/Controllers/Auth/EmailVerificationPromptController.php` | `__invoke()` | `method.nonObject` | signed in |
| `workbench/src/Http/Controllers/Auth/PasswordController.php` | `update()` | `method.nonObject` | signed in |
| `workbench/src/Http/Controllers/Auth/VerifyEmailController.php` | `__invoke()` ×3 | `method.nonObject` ×2, `argument.type` | signed in |
| `workbench/src/Http/Controllers/ProfileController.php` | `update()` ×4, `destroy()` | `method.nonObject` ×4, `property.nonObject` | signed in |
| `workbench/src/Http/Requests/ProfileUpdateRequest.php` | `rules()` | `classConstant.nonObject`, `argument.type` (same line) | signed in |

## PHPStan extension

| File | Site | Identifier | Reason |
|---|---|---|---|
| `phpstan/src/Internal/ConfigHelper.php` | `getterDescription()`, `getGetterType()` | `method.nonObject`, `return.type` | an enum getter is checked with its enum type |
| `phpstan/src/Support/BladeScanner.php` | `setAside()` ×2 | `argument.type`, `return.type` | the whole match and a block's own group are always strings |
| `phpstan/src/Support/ConfigSourceResolver.php` | `evaluate()` | `method.nonObject` ×2 (same line) | the evaluator runs the callback after it is created |
| `phpstan/src/Types/EagerLoadMap/EagerLoadMapType.php` | `mapEntries()` | `offsetAccess.notFound` | an unsealed array has its unsealed types |

## Mail

| File | Site | Identifier | Reason |
|---|---|---|---|
| `mail/src/Mailable.php` | `buildMarkdownHtml()`, `buildMarkdownText()` | `argument.type` | called only for a Markdown mailable |
| `mail/src/Mailable.php` | `buildDiskAttachments()` | `argument.type` | a missing attachment fails on the parameter type |
| `mail/src/Mailer.php` | `render()` | `argument.type` | a view to render has an HTML or text part |
| `mail/src/Mailer.php` | `sendMailable()`, `queue()`, `later()` | `argument.type` | the mail manager sets the queue factory |
| `mail/src/Transport/CloudflareTransport.php`, `ResendTransport.php` | `getAttachments()`, `doSend()` | `method.nonObject` | prepared attachment headers include the content type |

## SSH

| File | Site | Identifier | Reason |
|---|---|---|---|
| `ssh/src/PendingConnection.php` | `runAsync()` | `argument.type` | an operation that was not cancelled ran |
| `ssh/src/Terminal/Terminal.php`, `Tunnel/Tunnel.php` | `write()`, `read()` | `argument.type` | a closed stream fails on the parameter type |
| `ssh/src/Tunnel/Tunnel.php` | `stream()` | `return.type` | callers read the stream of an open tunnel |

## HTTP Server

| File | Site | Identifier | Reason |
|---|---|---|---|
| `http-server/src/ResponseBridge.php` | `announceTrailers()` | `argument.type` | a Trailer header set to null fails on `explode()`'s parameter type |

## Log

| File | Site | Identifier | Reason |
|---|---|---|---|
| `log/src/LogManager.php` | `createLogger()` | `offsetAccess.invalidOffset` | only `driver()` calls `get()`, with no config, so a null name throws before this |

## Engine

| File | Site | Identifier | Reason |
|---|---|---|---|
| `engine/src/Http/Client.php` | `request()`, `readEventStream()` | `offsetAccess.notFound` | a completed request has its stats |
| `engine/src/Http/Client.php` | `readEventStream()` ×2 | `method.nonObject`, `property.nonObject` ×2 (same line) | the stream is read while the client is connected |

## JMESPath

| File | Site | Identifier | Reason |
|---|---|---|---|
| `jmespath/src/Evaluation.php` | `callExtension()` | `callable.nonCallable` | an extension function has a callback |
| `jmespath/src/Factory.php` | `remember()` ×2 | `offsetAccess.invalidOffset` | the cache holds an expression while it is over capacity |
| `jmespath/src/Lexer.php` | `tokenize()`, `matchOr()` ×2, `inside()` ×2 | `return.type` | a position is read only while a character is current |

## Saloon

| File | Site | Identifier | Reason |
|---|---|---|---|
| `saloon/src/Http/RetryAfter.php` | `parseHttpDate()` | `method.nonObject` | Carbon throws for a date that does not match the format unless strict mode is off |
| `saloon/src/OAuthAccounts.php` | `identity()` | `method.nonObject`, `argument.type` (same line) | the database service provider sets the resolver, and a default connection is configured |
| `saloon/src/SaloonManager.php` | `send()` | `return.type` | only a fatal request has no response, and it was thrown above |

## gRPC

| File | Site | Identifier | Reason |
|---|---|---|---|
| `grpc/src/Server/PendingGrpcRegistration.php` | `withAttributes()` | `return.type` | the router runs the group callback before returning |

## Socialite

| File | Site | Identifier | Reason |
|---|---|---|---|
| `socialite/src/AbstractUser.php` | `offsetSet()` | `offsetAccess.invalidOffset` | a user attribute is not appended to |

## Framework tooling

This path is relative to the repository root.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `bin/sync-skeleton-config/sync.php` | `transform()` ×4 | `argument.type` ×3, `offsetAccess.notFound` (same line as one of them), `foreach.nonIterable` | the parser throws on a syntax error instead of returning null |

## Broadcasting

| File | Site | Identifier | Reason |
|---|---|---|---|
| `broadcasting/src/Broadcasters/MercureBroadcaster.php` | `broadcast()` | `method.nonObject` | an encrypted channel is accepted only with an encrypter |

## Concurrency

| File | Site | Identifier | Reason |
|---|---|---|---|
| `concurrency/src/ProcessDriver.php` | `run()` ×3 | `method.nonObject` (twice on one line) | the pool returns a result for every process it started |

## Connection Pool

| File | Site | Identifier | Reason |
|---|---|---|---|
| `connection-pool/src/BorrowRateTracker.php` | `prune()` | add `offsetAccess.invalidOffset` to the existing ignore | sampling starts before samples are pruned |

## Coroutine

| File | Site | Identifier | Reason |
|---|---|---|---|
| `coroutine/src/Waiter.php` | `wait()` | `return.type` | a child that finished set the result |

## DI

| File | Site | Identifier | Reason |
|---|---|---|---|
| `di/src/Aop/ProxyCallVisitor.php` | `rewriteMethod()` | `argument.type` | a rewritten method has a body |
| `di/src/Aop/ProxyCallVisitor.php` | `rewriteFunctionMagicConstant()`, `reserveArgumentVariables()` | `argument.type` | the visitor is rewriting a method |
| `di/src/Aop/ProxyCallVisitor.php` | `buildArgumentFunctionReplacement()`, `buildCurrentFixedArguments()` | `property.nonObject` | the visitor is rewriting a method |

## Events

| File | Site | Identifier | Reason |
|---|---|---|---|
| `events/src/CallQueuedListener.php` | `handle()` | `argument.type` | the queue worker sets the job before it calls `handle()` |
| `events/src/Dispatcher.php` | `createCallbackForListenerRunningAfterCommits()` | `method.nonObject` | the database service provider sets the transaction manager resolver |

## Filesystem

| File | Site | Identifier | Reason |
|---|---|---|---|
| `filesystem/src/FilesystemAdapter.php` | `putFileAs()` | `method.nonObject` | a file is given with its name |
| `filesystem/src/GoogleCloudStorageAdapter.php` | `readStreamWithOptions()` | `throw.notThrowable` | the cancellation error wraps the cancellation |
| `filesystem/src/LocalFilesystemAdapter.php` | `temporaryUrl()`, `temporaryUploadUrl()` | `argument.type` | without a temporary URL callback, the check above requires the URL generator resolver |

## Notifications

| File | Site | Identifier | Reason |
|---|---|---|---|
| `notifications/src/Channels/MailChannel.php` | `buildMarkdownHtml()`, `buildMarkdownText()` | `argument.type` | a message without a view has a Markdown template |
| `notifications/src/Messages/MailMessage.php` | `render()` | `argument.type` | a message without a view has a Markdown template |
| `notifications/src/DatabaseNotification.php` | `newQuery()` | `argument.type` | the base notification model declares its table |

## OpenTelemetry

| File | Site | Identifier | Reason |
|---|---|---|---|
| `opentelemetry/src/Context/HeaderBagGetter.php` | `getAll()` | `return.type` | a received header has a string value |
| `opentelemetry/src/Deferred/Metrics/DeferredMeter.php` | `weakenCallback()` | `property.nonObject` | a method closure has its class |
| `opentelemetry/src/Instrumentation/HttpServerInstrumentation.php` | `requestTraceAttributes()` | `argument.type` | a received header has a string value |
| `opentelemetry/src/Instrumentation/HttpServerInstrumentation.php` | `responseTraceAttributes()` | `argument.type` | an allowlisted response header has string values |
| `opentelemetry/src/Support/ProcessIdentity.php` | `resourceAttributes()` | `return.type` | a custom process identity has its class, name and index |

## Pagination

| File | Site | Identifier | Reason |
|---|---|---|---|
| `pagination/src/AbstractCursorPaginator.php` | `encodedUrl()` | `argument.type` | a paginator's path is a string |
| `pagination/src/AbstractPaginator.php` | `urlPrefix()` | `argument.type` | a paginator's path is a string |
| `pagination/src/AbstractPaginator.php` | `viewFactory()` | `argument.type` | the pagination service provider sets the view factory resolver |
| `pagination/src/LengthAwarePaginator.php` | `pageLinks()` | `return.type` | the reserved first slot is filled with the previous link |

## Process

| File | Site | Identifier | Reason |
|---|---|---|---|
| `process/src/PendingProcess.php` | `resolveAsynchronousFake()` | `argument.type` | a finished process result has an exit code |
| `process/src/Pipe.php` | `run()` | `return.type` | a pipe with at least one process returns its last result |
| `process/src/ProcessPoolResults.php` | `offsetSet()` | `offsetAccess.invalidOffset` | a pool result is not appended to |

## Rate Limiter

| File | Site | Identifier | Reason |
|---|---|---|---|
| `rate-limiter/src/CalendarWindow.php` | `localDate()` | `return.type` | Carbon throws for a date that does not match the format unless strict mode is off |

## Reverb

| File | Site | Identifier | Reason |
|---|---|---|---|
| `reverb/src/Protocols/Pusher/Server.php` | `message()` | `offsetAccess.notFound` | rate limiting is configured when its limit is exceeded |
| `reverb/src/Protocols/Pusher/Server.php` | `messageLimit()` | `offsetAccess.notFound` ×2 (same line) | callers check that rate limiting is configured |
| `reverb/src/Servers/Hypervel/WebSocketHandler.php` | `onOpen()` | `method.nonObject` | the handshake matched a route |

## Schema Parser

| File | Site | Identifier | Reason |
|---|---|---|---|
| `schema-parser/src/Parsing/ParseState.php` | `indexTables()` | `return.type` | initialized above |

## Sentinel

| File | Site | Identifier | Reason |
|---|---|---|---|
| `sentinel/src/Drivers/Driver.php` | `authorizeAccessingViaReverseProxies()` | `argument.type` | a served request has a client address |
| `sentinel/src/Drivers/Hypervel.php` | `authorize()` | `argument.type` | a served request has a client address |

## Server

| File | Site | Identifier | Reason |
|---|---|---|---|
| `server/src/Server.php` | `initServers()` | `argument.type` | a created server has its primary port |

## Server Process

| File | Site | Identifier | Reason |
|---|---|---|---|
| `server-process/src/AbstractProcess.php` | `getListenSocket()` | `method.nonObject` | the listener runs inside the started process |

## Tinker

| File | Site | Identifier | Reason |
|---|---|---|---|
| `tinker/src/Console/TinkerCommand.php` | `getCommands()` ×2 | `method.nonObject` | a command runs inside a console application |

## Translation

Reported only for the Validation rules that use the trait.

| File | Site | Identifier | Reason |
|---|---|---|---|
| `translation/src/CreatesPotentiallyTranslatedStrings.php` | `pendingPotentiallyTranslatedString()` | `method.nonObject` | the validator sets itself on the rule before validating |

## WebSocket Server

| File | Site | Identifier | Reason |
|---|---|---|---|
| `websocket-server/src/HandshakeHandler.php` | `handleHandshake()` | `method.nonObject` | the handshake matched a route |
| `websocket-server/src/HandshakeHandler.php` | `handleHandshake()` | `argument.type` | the server validated the key before routing |
| `websocket-server/src/Middleware/ValidateOrigin.php` | `handle()` | `argument.type` | a received header has a string value |
| `websocket-server/src/Server.php` | `onHandshake()` | `method.nonObject` | the handshake matched a route |
