# Remove Tenancy from Hypervel 0.4

The 0.4 release focuses on removing Hyperf dependencies and aligning with Laravel. First-party Tenancy belongs on `next`. Make one self-contained commit on `cleanup` so each subsequent package removal starts from a working framework.

Use the behavior of a current installation without Tenancy as the baseline. Trace changes from #822, #869–871, #878–885, #887, #890, #892–896 and #919 through later fixes. Whole PR reversions would lose unrelated fixes, typing improvements and newer functionality. Keep ordinary application partitioning, public extension points and optimizations that work independently. Remove state and work whose sole purpose was to support Tenancy. Preserve the original checkout used by private consumers.

## Source and packaging

1. Remove `src/tenancy`, its Composer replacement, both namespace mappings and helper autoloading. Drop the development provider exception in the package consistency test. Move GMP to development requirements for the Eloquent casting tests. Check each split manifest against surviving imports, including Container in Nested Set, URI interfaces in Sanctum and Symfony Console in OpenTelemetry. Keep Domain Parser for its own removal.
2. Remove the 20 package-owned `Integrations/Tenancy` directories and all registration, config, state and callbacks that activated them. Trace the callers beyond those directories so the normal path has no empty policy checks, cache partitions or unused worker state.
   - Restore ordinary Sanctum, JWT, Passport and OIDC models, guard caches, credentials, cookies, signing keys, installer, discovery and middleware. Delete Passport's tenancy modes and shared tenant routes. Preserve custom callbacks, token validation and explicit route mounting.
   - Remove tenant login restrictions, challenge keys and origin fallbacks from Fortify and Passkeys. Preserve guard isolation, application overrides, URL defaults and safe orphan pruning.
   - Remove tenant context capture, cache scopes and write checks from AI and Saloon. Keep application-defined policies. Restore Activity Log's normal keys, buffering and cleanup. Remove tenant UUID, purge and write paths from Permission and Pennant. Preserve team checks, standalone partitions, migration cache eviction and invalidation across overlapping stores.
   - Remove Scout's partition marker, purge-only filter bypass, index ownership checks and adapter fixtures. Preserve ordinary callbacks, filtered deletes, filter configuration and scoped search keys. Remove tenant behavior from Nested Set, gRPC, MCP, Head, Horizon, OpenTelemetry, Telescope and Sentry while retaining normal instrumentation and request isolation.
3. Keep the standalone branches of AI, Activity Log, Passport, OIDC, Sanctum, Permission, Pennant, Saloon and Notifications migrations, publishing stubs and Testbench fixtures. Delete the two tenant-only OAuth migrations. Preserve normal column types, keys, indexes and connection selection. This targets fresh 0.4 installations.
4. Remove the internal Auth cache prefix, Log context reconciliation, broadcast default middleware injection, notification model forwarding, deferred tenant command scope and tenant-only cache coordination options. Keep normal store validation, cache failure handling, broadcaster resets and incomplete-class diagnostics. Return shared CORS handling to HandleCors and model discovery to PruneCommand. Keep path, module and CORS behavior. Remove tenant-only Eloquent key and pruning hooks. Keep general queue context and lock scopes, SQL validation conditions, channel authorization, database session pinning and schema helpers.

## Tooling and documentation

- Remove Tenancy PHPStan bootstraps and extensions, schema conditions, cache inputs and type assertions. Advance the migration cache format to 24 so previous records are discarded. Load the stock optional migrations through a dedicated PHPStan fixture so source and type analysis still see the model columns.
- Remove Tenancy tests, fixtures and resets across packages, preserving unrelated assertions in mixed tests. Remove cross-database archive CI, the tenancy gRPC server and enabled skeleton setup. Keep a renamed ordinary split-package installation check covering the surviving packages.
- Remove the guide, navigation, README claims, configuration instructions, cross-links, obsolete examples, package differences and active maintenance entries. Keep historical plans and unrelated examples using application-owned tenant identifiers.

## Verification

Review the complete diff and search tracked paths, references and indirect callers for leftovers. Check Composer discovery, skeleton config, native imports, facades and split installation. Run affected PHPUnit files or ParaTest with four workers, analyzer tests, Testbench and `composer analyse` sequentially. Check representative standalone migrations and package behavior. Run `composer lint:fix` before review. Resolve failures at their source, repeat affected checks, self-review and obtain independent signoff before committing whole files together.
