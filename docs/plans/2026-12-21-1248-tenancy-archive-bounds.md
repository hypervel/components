# Bound relational tenant archives

Make the normal tenant export and import commands work for wide tables, large values and composite keys across SQLite, MySQL, MariaDB and PostgreSQL. A row count alone cannot bound a read, a queue delivery or a SQL statement. Keep those three decisions separate.

This plan covers relational tables and the global reference and morph ledgers. Import readiness and recovery share the branch and PR but have their own plan. Row attachments and independent datasets build on these limits separately. Keep this change free of application-specific package logic, migrations and query builder changes.

## Start with the failing cases

- `Database/Import/TenantImporter::whereIdentities()` expands each composite identity into an OR branch. At the default 1,000 rows the generated SQLite query fails with “Expression tree is too large”. Both replay and global dependency checks use this method.
- `insertObject()` passes every missing row to one `Builder::insert()`. The builder sorts the columns and issues one statement. A thousand rows with 42 fields need 42,000 parameters. That exceeds `SQLiteConnection::maxBindings()` even on builds accepting more. Two SQLite inserts with 32,760 and 9,240 bindings persisted all 1,000 rows in a focused probe. With 66 fields it also exceeds the MySQL, MariaDB and PostgreSQL framework limits. Queue's `InsertsDatabaseRows` handles fixed binding counts alone and owns different transaction behavior.
- `TenantExporter` loads a whole page before converting values. A row transformer can also inline a body that was tiny in SQL. Reducing the row count for every table wastes narrow batches and cannot make a single statement fit. A PDO cursor pins a session while consumed and does not guarantee unbuffered transport. Avoid holding one across transforms, writes and readback.

Implementation paths below start at `src/tenancy/src/` unless qualified. This is a Hypervel feature. Laravel and Hypervel support row comparisons and distinct columns but reject multi-value tuples in `whereIn()`. Use their existing builders and keep tuple membership local to the importer.

## Preserve automatic tenancy

Read [Automatic Tenant Behavior](../../src/docs/tenancy.md#automatic-tenant-behavior) and the archive sections together. Installing Tenancy enables it across the framework. Each operation still needs explicit ownership because it runs outside normal model scoping.

- Keep `TenancyServiceProvider` and `TenantTablePolicyRegistrar` as the integration point. Use `DataOperationPreflight` and `TenantTableGraph::archiveTables()` for owned tables, ordered portable keys, types, exclusions, omitted generated fields, cycles and declared global dependencies. Include tables discovered by ownership alone and package-registered policies. No parallel table list, new tenant flag, per-package opt-in or use of purge's less restrictive graph.
- Keep `ExportTenantData` and `ImportTenantData` landlord jobs (`NotTenantAware`), existing operation locks, leases, identity, timeouts, continuations and events. Preserve `withoutTenantScope()`. It sets bypass while retaining the current tenant and restores prior state in `finally`. Raw builders do not gain an Eloquent `TenantScoped` filter. Reuse `constrainTenant()` for sizing and data reads and `ownerColumn()` for replay and restore, including aliases, the configured root key and `tenant_id` on owned tables. A global lookup reads only the identities reached from the filtered source. Never attach the tenant predicate to the global target.
- Keep PostgreSQL `RlsSessionConfigurator` in control on every borrow, including replica reads and writer fallback. No manual session variables, disabled policies, tenant switching or child coroutine to do the reads. Bypass does not follow a child. Keep the shared archive disk from `exportDisk()` and use the normal repository and access-cache invalidation paths.
- Validate incoming archive ownership with `ensureRowIsOwned()` before import transformation. For table transformers check that the projected owner equals the input on export and on each retained import row. A transformer can change `tenant_id` while preserving an `id`-only portable key. Reject that as misconfiguration before publishing an unusable archive or writing the wrong owner on import. Reuse the portable-key check when it already covers ownership. Keep import skips and the configured root key.

## One target, two delivery limits

In `src/tenancy/config/tenancy.php` and the matching `src/docs/tenancy.md` example, group the settings under `data_operations`.

```php
'chunk_size' => 1000,
'chunk_bytes' => 8_388_608,
'chunks_per_delivery' => 100,
```

Read the required `tenancy.data_operations.chunk_bytes` with `integer()`. Extend `Support/ConfigurationValidator::validateDurations()` alongside the existing positive counts. Reject a product larger than `PHP_INT_MAX` with `intdiv` after validating positivity. Purge and discard deletion batches keep their current count rules.

Construct `Database/Archive/TenantArchiveDeliveryBudget` locally for each producing or publishing delivery and each Preflight, Insert or Restore delivery. Replace the by-reference remaining counts and `objectBudget()`. One instance spans all groups in that invocation. Set remaining objects to `chunks_per_delivery` and remaining bytes to `chunks_per_delivery × chunk_bytes`. `consume()` subtracts one object and its charge. Do not bind it, put mutable state on shared services or serialize it into a job.

| Completed work | Charge once |
|---|---|
| Produce a verified temporary object, including repair | Sum of decoded archive row bytes |
| Publish a new or repaired final copy | Encoded object bytes including header |
| Preflight, Insert or Restore an object | Decoded archive row bytes including skipped or already present rows |

```php
$budget->consume($header->rowBytes);
// Advance the existing cursor, including a move to the next group.
if ($budget->exhausted()) {
    // Return the stage's existing continuation with that cursor.
}
```

Finish the crossing object and stop on either limit (`<= 0`). Charge before clearing the previous header at a group boundary, after successful work including transaction and cache effects. Keep domain and skipped-row counters. Empty groups, tail inspection and already verified copies do not spend the budget. Recharging them could prevent progress indefinitely. Prepare handles one root, Finalize its existing lifecycle transaction. Retain continuation and failure semantics, including replay from the delivery's original cursor. No extra lookahead read for the next object, per-object checkpoint or time heuristic.

## Archive size facts

Keep decoded bytes as the object and import target. Two rows with 3 MiB each of three-byte UTF-8 characters fit together at 8 MiB but take over 12 MiB as escaped NDJSON. Binary expands by a third. Charging encoded bytes would split both work and queue deliveries based on representation. Publication alone pays for the encoded copy.

1. In `TenantArchiveRowCodec` define a shared decoded-value count. Sum string byte lengths, zero for null, one for booleans, 32 bytes for projected PHP integers or floats and nested values recursively, excluding field names and JSON syntax. Canonical numeric values and JSON columns already travel as strings. For the exact versioned binary wrapper derive decoded length from base64 length and padding. Preserve normal codec validation.
2. Keep `TenantArchiveObjectWriter::write()` the owner of object facts. Accumulate decoded sum and maximum during its existing row loop. The producer bounds each sum before adding a row. Use the spool position before the header rewrite for encoded bytes including newlines. `Filesystem::copy()` returns only success, so the verified header supplies the publication charge. Keep the key sort, streamed NDJSON, body checksum, fixed header rewrite, local spool, upload and readback. Share the codec's sizing function with the producer. No extra encoding, binary copy or storage request.
3. Update `TenantArchiveObjectHeader` and `TenantArchiveManifest` together to format 2. Use a single current format. `TenantArchiveIdentity::archive()` already includes the manifest version. Leave the logical schema fingerprint and transformer versions alone. Add fixed-width `object_bytes`, `row_bytes` and `largest_row_bytes` (running maximum through this sequence) to the header, its ordered field list, checksum, creation, parsing and verification. The three extra quoted fields make `BYTE_LENGTH` 448 including the newline. Verify against `encode()`. Keep 19-digit range checks, allow zero only for decoded size fields and check cumulative row-count overflow before addition. Require encoded size greater than the header, first maximum at most this object's sum and subsequent maximum between the previous maximum and `max(previous maximum, row_bytes)`. A smaller current object can follow a much larger one.
4. `TenantArchiveObjectReader` counts the bytes actually spooled with its existing checksum and row count. Retain strict identity and predecessor validation including direct predecessor header reads on resume. Use the checksummed decoded facts like the existing cumulative count. Validate their relationships against the predecessor when supplied. Keep header-only reads cheap. Never add a decoding pass just to publish. Keep rejection of malformed, mismatched and unsupported archive data and the existing distinction between repairable temporary tails and protected final paths.
5. Extend `groupSummary()` from the verified tail. Carry `largest_row_bytes` alongside `object_count` and `row_count` or `fact_count` in all three manifest lists. Empty groups report zeros. Update construction, strict validation, PHPDoc shapes, preflight group mapping, final-object checks in `readObject()` and fixtures together. Compare the last header's running maximum and cumulative count with the manifest before applying that object. Keep the manifest bounded by groups, independent of object count. No array of object sizes or scan of earlier bodies.

## Export without loading a count-sized page of payloads

In `Database/Export/TenantExporter` share the group loop for tables, references and morphs. Keep their existing query factories, row conversion and cursor projections. Replace duplicated produce/repair loops with one resume step and the same bounded producer for first write, retry and replacement. Use local iterables or closures for the different query shapes. Avoid a second graph, generic strategy hierarchy or durable range state.

1. Recover the last verified header and portable key or ledger identity using `TenantArchiveTailFinder` and `readTail()`. On a repairable failed last object, verify its predecessor and write at the failed sequence. Delete the bad temporary tail only if the remaining source really is empty. Keep errors for an invalid predecessor, path conflicts and storage failures. Resume from the **last written row**, never a previously planned endpoint. Keep the committed-manifest short circuit, candidate identity checks, morph validation, missing-target checks and manifest-last publication.
2. Order by `effectivePortableKey()` for tables, `array_keys($reference->targetIdentityColumns)` for references (the graph sorts this map) and `$morph->targetKey` for morphs. Use qualified `target` keys on joined ledgers. Keep positional FK pairing and put the target on the left. On SQLite use `target.key = +source.key` for foreign keys so the parent's collation and affinity govern both joins and missing-target probes. Apply `ConstrainsTenantExport::exportable()` at `$source->asOf` before cursor, order and limit, including the aliased source subquery. Group the filter’s predicates before adding ownership and bounds so OR cannot bypass either. Preserve joins, bindings, non-null and alias filters.

   Omit the fixed `tenant_id` from owned-table ordering and comparisons only. A tenant-only key identifies one row. Use `whereRowValues()` for compound bounds except on MySQL and MariaDB, which repeatedly scan earlier rows. There express each bound as nested comparisons, e.g. `a < ? OR (a = ? AND b <= ?)`. Only the last upper comparison is inclusive. Use the same bounds for sizing and payloads. Select unambiguous aliases for keys and estimated bytes. Never compare key order in PHP.

   Deduplicate ledgers by target identity with `$query->distinct($qualifiedKeys)` on matched rows. Hypervel's PostgreSQL grammar emits `DISTINCT ON`. Start `ORDER BY` with those same keys. A probe with duplicate references and a plain PostgreSQL `json` field failed under full-row `DISTINCT` because `json` has no equality operator. Identity-only distinct returned one correct row. Other grammars retain ordinary `DISTINCT`. The graph requires a unique target, so each identity has one compatibility projection. For left-join missing-target probes select only source identity aliases. Selecting compatibility there is unnecessary and has the same JSON issue.
3. Decide once per group whether the full raw page fits. Use `TenantArchiveRowCodec::schemaColumnsFor()` and the graph's original `type` and `type_name` by column name. Count identity and compatibility fields separately, even if they overlap. Fetch directly for the unique root, `chunk_size = 1` or a known upper bound per row no greater than `intdiv($chunkBytes, $chunkSize)`. This saves one select and, on replicas, a position check per full narrow page. Reuse the same query and actual projected-row splitting below.

   On MySQL, MariaDB and PostgreSQL allow conservative bounds for physical scalar types (including tinyint used as boolean), 36 for native UUID, 64 for temporal types by `type_name` regardless of precision or time zone, four per character for explicitly bounded `char(n)` and `varchar(n)` including PostgreSQL's `character(n)` and `character varying(n)`, and `n` bytes for `binary(n)` or `varbinary(n)`. Use only recognized, enforced widths. Treat SQLite declared lengths and affinities as unbounded. Fall back to sizing for unknowns, unbounded text, decimal, JSON and large binary fields.

   Otherwise select only keys and a null-safe byte estimate ordered after the cursor, limited to `chunk_size`. Build the expression once. Use fixed allowances for small scalar types (20 for integer, 32 for float, 1 for boolean). Use actual lengths for variable data and sum `COALESCE(length_expression, 0)`. Wrap identifiers through the grammar and qualify ledger columns on `target`. Parenthesize groups of additions for SQLite. A flat sum hit the depth limit at 1,000 text columns. Groups of 100 worked through 1,200 columns. Include the ordered keys in the projection.

   | Engine | Byte expression for a wrapped field |
   |---|---|
   | MySQL / MariaDB | `OCTET_LENGTH(field)` |
   | PostgreSQL | `octet_length(field)` for bytea, `octet_length(CAST(field AS text))` otherwise |
   | SQLite | `length(CAST(field AS blob))` to include UTF-8 and embedded NUL bytes |

4. Greedily consume the window into successive ranges with summed estimates up to `chunk_bytes`. Admit an oversized first row alone. Fetch full rows for each `(after, endpoint]` with the same predicates, order and count limit. Advance the local cursor even across a range emptied by retention. When a fetch hits the row cap use the last returned key as the next lower bound. This avoids skipping rows if the read source changed. Use all remaining hints before sizing again unless the delivery ends. Use keyset reads throughout. No window functions or higher engine minimum.
5. Execute every materialized query inside `TenantExportSource::read()`. Rebuild or clone on the connection supplied for that read. A later read can switch between a caught-up replica and the writer. Keep the commit-position check and fetch inside the same non-reconnecting pin. Never return an unevaluated builder or cursor from that callback. Keep lifecycle decisions on the writer and use `ConnectionResolver::releaseIdleConnections()` at shared boundaries before unrelated long storage waits, preserving transactions and explicit pins. Avoid per-row releases.
6. Convert one row at a time through the current codec and transformer or ledger aliases. Enforce both count and decoded bytes on actual projected rows. A growing projection can split a planned range. Flush the accumulated object before adding a crossing row, and write a single oversized row alone. Flush at the count or byte limit without consuming another row. If a crossing row was already transformed when the delivery ends, discard it and resume by verified tail. Transforms already have to be replayable. Flush any partial object at the end of the group. Keep memory to one size window, a bounded fetch and the current object plus at most the crossing row. Release spent payloads before fetching more. Estimates and key pages are not snapshots or hard memory limits.

Use `TenantArchivePublisher::publishGroup()` for the publication charge on both copy paths. Preserve verified reuse, identity checks on repair, changed-header detection across copy, final prefix continuity, event boundaries and cleanup. A valid existing copy costs no new object slot.

## Destination statements

### Use the connection's limits

Keep one small `Database/Archive/TenantArchiveStatementLimits` helper owned by the importer invocation. Supply the current connection, target and statement shape. Compute limits only for stages issuing these queries. The same batch logic handles converted keys and inserts. No global setting, connection-name cache or SQL parsing.

- Use `PdoConnection::maxBindings()` (32,766 SQLite, 65,535 MySQL/MariaDB and PostgreSQL) with the existing `PdoConnection::DEFAULT_MAX_BINDINGS` fallback for non-PDO, as in `TenantArchiveSQLiteNumbers`. Include all fixed bindings and their bytes, including tenant predicates even when the key also contains `tenant_id`. Preserve SQLite's existing numeric projection batching.
- For built-in MySQL and MariaDB connections use the writer's `@@SESSION.max_allowed_packet` and actual `PDO::ATTR_EMULATE_PREPARES`. `MySqlConnector` defaults to emulation but applications can override it. Reuse the packet ceiling in a delivery-local `WeakMap` keyed by writer PDO. One scalar select per object could add 100 round trips per default delivery, even on the same writer. Read prepare mode from the writer when refining a singleton. Do not retain handles in map values. Use the active object transaction or a short `withPinnedSession(..., reconnect: false)` for dependency reads. Keep storage waits outside.
- Use the grammar's actual SQL for a single item, including prefixes and existing predicates. Account incrementally for each repeated placeholder group and separator. Do not recompile a growing statement per row. Size converted values after `importColumnBindings()` and binding preparation. Strings use bytes, SQLite `BinaryParameter` uses `strlen($value->value)`, PostgreSQL bytea already includes its hex expansion. Budget null markers, scalar representations, lengths, parameter types and statement overhead. Use a conservative margin for batching. Include worst-case string expansion when emulating, since quoting can double the payload. Do not quote or copy every ordinary value.
- Flush a nonempty batch before exceeding the binding limit, target including overhead, or packet ceiling. Reserve worst-case escaping only against the hard limit. A single item can exceed the soft target. Refine only borderline singletons. For emulated prepares count one command byte, SQL excluding placeholders and the prepared literals. Use the writer's `PDO::quote()` on strings including binary, four bytes for null and decimal length for prepared integers. For native prepares check prepare SQL and execute data separately. Keep the calculation local to these bindings. Count command and statement fields, null bitmap, new-types flag, parameter types and length-prefixed strings or bound integers. Never use the escaped length to reject a native statement. Leave unsupported single-statement binding shapes to the driver.

  On isolated MySQL 8.4 and MariaDB 10 with a 65,536-byte packet ceiling, an emulated command of 65,535 bytes succeeded and 65,536 disconnected the session (1153, then 2006). A native one-string insert succeeded with 65,518 value bytes and disconnected at 65,519. Compare strictly below the ceiling. Do not send an oversized singleton and rely on transaction cleanup.
- Add a destination-specific `TenantImportException` factory reporting table or ledger, statement kind, byte requirement and destination limit. Advise raising the destination limit and reconnecting workers before retrying the same archive. Never include values, call this corruption, recommend a smaller batch for a single-row failure or change server limits. Preserve unrelated database, filesystem and cancellation errors.

### Split lookups separately from writes

In `TenantImporter::existingRows()` and `ensureDependencyRowsMatch()` batch **only converted identity values** against the existing lookup SQL and bindings. Use fresh clones of the base writer query. Keep the existing requested result columns for replay and compatibility comparisons. Use `whereIn()` for a scalar. For a composite, use grammar-wrapped column names and bound values in the explicit column order. For a pair of columns the two SQL forms are shown below.

```sql
-- SQLite
select target.* from items as target
join (values (?, ?), (?, ?)) as ids
  on target.code = ids.column1 and target.revision = ids.column2
where target.tenant_id = ?
-- MySQL, MariaDB, PostgreSQL
where tenant_id = ? and (code, revision) in ((?, ?), (?, ?))
```

```php
$tuple = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
$tuples = implode(', ', array_fill(0, count($batch), $tuple));
$bindings = [];
foreach ($batch as $identity) {
    foreach ($columns as $column) {
        $bindings[] = $identity[$column];
    }
}
```

On SQLite use `joinSub("values {$tuples}", 'ids', ...)` and `addBinding($bindings, 'join')`. Qualify the selected target columns and put them on the left of each comparison to retain native affinity and collation. Keep tenant predicates on the owned target. Analyzed SQLite tables can scan the whole table with `IN (VALUES …)` where the join probes the full index. Other engines use `whereRaw()` with the grammar's `columnize()` and the bound tuples. Both avoid repeating names and nested builders for every identity.

Flatten by column name. `importColumnBindings()` sorts its own keys. Raw `array_values()` can silently permute them. No empty query, interpolated values, OR chains or tuple serialization in SQL. Preserve the current identity maps (`portableKeyIdentity()` and `columnsIdentity()`), exact equality after database matching, per-fact compatibility checks, missing-target errors, SQLite numeric conversions and original row indexes. Release each batch's results after matching. A wide non-key field must not force per-row key lookups.

### Apply at the actual write boundary

- In `preflightImport()` and on the initial queued Preflight cursor, after schema validation, use `largest_row_bytes` to reject an impossible unchanged MySQL/MariaDB insert before reading objects. Canonical strings stay strings, binary decodes to its measured length, booleans cost at least one byte and null contributes zero. Reject when this lower bound reaches the packet ceiling. This avoids creating a shell or discarding a stale one for an archive known to be impossible. Exclude transformed and deferred tables. A global compatibility payload is not an identity binding. Check ledger parameters during their normal reads. Do not scan ordinary table bodies. A matching shell can already contain the large row. Only on a would-be rejection check `findTenant()` on the writer and leave exact-manifest replay to the actual missing-row checks.
- Keep the locked create path in `prepareDelivery()` and `ModelPersistence::save()`. For lifecycle-owned shell inserts with an imported manifest hash on MySQL or MariaDB, check the parent result of `Tenant::getDatabaseAttributesForInsert()` and return it unchanged. This internal override sees the final settings, binary casts (`PDO::PARAM_LOB` quoting) and `activated_at` added by the creating observer. Earlier checks miss bindings. Preserve vetoes, timestamp handling, slug diagnostics, same-manifest reuse and discard decisions. No model state or packet query for ordinary creation.
- In `insertObject()` validate ownership, skip decisions and identity once per row. Verify existing rows exactly, including destination-owned validation and initial-null versus restored deferred values. Only missing rows go to the insert batcher. Null deferred fields first, validate destination state and bind the final values. Feed converted inserts incrementally to the batcher instead of retaining a second full copy. Keep the verified source object as the unit of replay. A smaller destination target cannot shrink the original read. Keep one transaction per verified object across all batches. Preserve domain and access-cache eviction after commit for inserts and replay. Continue recording skipped counts once per applicable row.
- In `restoreObject()` apply updates in order by portable key and tenant, skipping omitted and all-null rows. Earlier writes can supply later targets. Let enforced foreign keys check the tenant and roll back on failure. On SQLite check the writer’s `pragma('foreign_keys')` once inside each object transaction that writes. If off, verify the stored rows before commit in bounded batches of their portable keys. For each owned FK touching a restored column, reject a non-null tuple with no matching parent using `NOT EXISTS` and the same SQLite parent comparison as export. Include shared columns, exclude globals and preserve replay even when the changed-row count is zero.
- On a failed transaction return no advanced cursor and do not activate or clear the shell. A retry after correcting a limit uses the existing manifest and verifies committed rows. Keep the original exception chain through cleanup and cancellation. No additional persistent state, queue or retry mechanism.

## Verification and documentation

Start with the SQLite reproducer and a real wide insert. Extend existing fixtures under `tests/Tenancy`, then cover engine-specific behavior under `tests/Integration/Tenancy`. Test observable outcomes. Reuse existing tail, event, cancellation, domain, activation, schema and codec coverage.

| Coverage | What to prove |
|---|---|
| `ConfigurationValidatorTest`, object reader/writer and manifest tests | Invalid settings and overflow fail. Real multibyte, binary, null and nested rows produce correct sizes. Check an empty group, a smaller object after a larger one, corruption, wrong totals and interrupted publication. Update format factories and expected identities from independent fixture data. |
| `TenantExporterTest` and `TenantExportSourceTest` | A bounded narrow page needs no sizing query. One wide-page key window supplies multiple fetches. A vanished range cannot hide later rows. Grow a row during export, cross the target, resume from a verified tail, repair it and publish with no loss or duplication. Check filtered ledger contents, single oversize progress, unchanged count-limited batching and replica catch-up between reads. |
| `TenantImporterTest` | Use real wide columns and capture binding counts with a query listener. Inserts split under the framework cap, compact keys stay together, replay still detects a changed value. Check a smaller destination budget across groups, successful skip and shrink, impossible unchanged row before body reads and exact-manifest replay after a limit change, reconstructed root and transformed growth failures, late-batch rollback and successful retry. Exercise real Restore rollback on both SQLite settings with a shared global key and a partially overlapping owned FK. |
| Framework isolation | Two tenants with overlapping keys, a registered policy and an automatically discovered table. Exercise a disjunctive retention filter across pages and ledgers. Check ambient context restoration and both transformer directions with an id-only key. Reuse current session-transition RLS and replay cache tests. |
| Shared `Database/TenantArchiveBatchDatabaseTest` | Use `RequiresDatabase` like `TenantArchiveRowCodecDatabaseTest`. Cover typed size expressions (UTF-8, embedded NUL binary, exact decimal, nullable, JSON/JSONB including plain PostgreSQL `json` on both ledger paths), duplicate source references, distinct target compatibility and composite range order. Use 1,000 composite pairs with non-alphabetical column order, crossed pairs and another tenant. Compare native equality with small bound controls under case-sensitive and insensitive collations. Exercise actual replay and dependency lookup. Check SQLite parent collation and affinity. Keep `Sqlite/TenantImporterCollationTest` and `CrossDatabase/TenantArchiveRoundTripTest`. |
| MySQL / MariaDB | Use a test-only packet ceiling on real connections in both prepare modes to exercise splitting, fixed bindings and a fitting singleton with heavy escaping. On an isolated low-packet instance verify the actionable rejection and successful retry after raising the limit and reconnecting. Check the final root bindings after creating observers run. Keep server reconfiguration out of CI. Never change a shared server. |

Measure query counts by window, range, batch and writer session, with no wall-clock or optimizer assertions in CI. Compare narrow and wide reads, high fan-out ledgers and deep composite cursors with current `0.4`. Inspect plans, rows examined, I/O, peak memory and connection retention on representative engines. Off-page values and PostgreSQL JSON casts can require extra reads. Check deep pages for repeated scans of the same tenant. Check that a narrow bounded page uses one select and a large projection consumes its whole sizing window. Before benchmarking confirm the machine is idle with the owner. Apply `docs/agents/performance-audits.md`, investigate alternatives and seek approval before accepting a meaningful regression or public contract change.

Update [Tenancy](../../src/docs/tenancy.md) under data operations and export/import. Replace the count-only sizing advice with the soft target, one large row, smaller destination, skip and replay rules, and actionable packet errors. Size worker timeout for a normal delivery plus the largest crossing object and its verification and keep queue visibility and overlap settings consistent. Explain why repeating a timed-out delivery may never progress. Keep examples framework-only. No Laravel porting change.

Check Components source, tests, config and docs plus application and package consumers for affected callers, overrides, transformer policies and complete `data_operations` replacements. Include the header fixture in `InspectableTenantArchivePublisher::verifyObject()` and manifest fixtures in queue and action tests. Run downstream export/import and replay tests for inlined binary bodies, skipped rows and destination-owned fields. Keep private references out of framework code and user docs. Remove superseded page loops, OR predicates, counters and stale comments or PHPDoc. Review the full diff against the automatic tenancy and archive contracts.

From the Components root run checks sequentially with bounded timeouts. Use `vendor/bin/phpunit --no-progress` for individual regressions and `composer test:parallel -- --processes=4 --no-progress tests/Tenancy` for the package. Run the affected native tests with configured services, checking for skips. Follow `.github/workflows/databases.yml` for the shared and cross-database runs. Run `composer analyse`, `composer analyse:tests` and `composer lint:fix` at the implementation checkpoint, inspect formatting changes and repeat affected checks. Request peer code review with the results before committing.
