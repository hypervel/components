# Include independent datasets in tenant archives

Use the existing export and import commands and automatic discard for tenant data that has no single owning SQL row. Examples include an audit bundle that survives pruning of its original rows and a range streamed from an analytics store. A row transformer cannot discover either reliably. A completion listener runs too late to gate publication or activation.

Build on [archive bounds](2026-12-21-1248-tenancy-archive-bounds.md), [import readiness](2026-12-21-1335-tenancy-import-readiness.md) and [row attachments](2026-12-21-1414-tenancy-row-attachments.md) in this PR. Keep one format 2, object reader/writer, queue, delivery budget and lease protocol. Paths start at `src/tenancy/src/`. The owning package handles data selection, consistent cutoffs, source readiness, expiry and idempotent writes. No normal request, ingestion or query work.

## Registration and public API

Add `Contracts/TenantArchiveParticipant`. Use the existing `Contracts/Tenant` and Eloquent `Model` intersection. Archive values live in `Database/Archive`. Add purpose and array shape PHPDoc when implementing.

```php
interface TenantArchiveParticipant
{
    public const string TAG = 'tenancy.archive-participants';

    public function key(): string;
    public function version(): int;

    public function validateImport(Model&Tenant $tenant, TenantArchiveManifest $manifest): void;
    public function ensureDestinationIsEmpty(Model&Tenant $tenant): void;

    /**
     * @param null|array<string, mixed> $cursor
     * @param Closure(TenantArchiveDatasetChunk): bool $write
     */
    public function export(
        Model&Tenant $tenant,
        string $operationUuid,
        ?array $cursor,
        Closure $write,
    ): TenantArchiveResult;

    /**
     * @param array<string, mixed> $metadata
     * @param resource $contents
     */
    public function import(
        Model&Tenant $tenant,
        TenantArchiveManifest $manifest,
        array $metadata,
        mixed $contents,
    ): TenantArchiveResult;

    public function discard(Model&Tenant $tenant, string $manifestHash): TenantArchiveResult;
}
```

- Tag during provider registration or boot. Follow `DataOperationPreflight::externalStateCleaners()`. Resolve via `DataOperationPreflight::archiveParticipants()` once per relevant invocation, validate the contract, nonblank stable unique key and positive integer version. Order by key with `SORT_STRING`. Keep the key as a string in serialized entries even for numeric-looking names. No runtime registry, application-specific imports or optional transport dependency. Keep instances stateless across deliveries.
- Final readonly `TenantArchiveDatasetChunk` has a private constructor. `file(array $cursor, array $metadata, TenantArchiveFile $file)` describes an existing file. `stream(array $cursor, array $metadata, iterable $contents)` supplies lazy byte strings. The cursor identifies the position **after** the chunk. Use deterministic keyset ranges, never an offset into a changing list. Keep domain identity in metadata for replay. Cursor and metadata are bounded JSON maps, with `[]` allowed for empty metadata. Validate round trips with the archive's JSON flags. Require a nonempty cursor different from its immediate predecessor. The participant owns ordering. Do not track cursor history. Never put streams or file lists in a job or manifest.
- Final readonly `TenantArchiveResult` has `complete(array $metadata = [])`, `incomplete()` and `blocked()` factories. Only complete export uses metadata, for bounded whole-dataset facts such as source frontiers. Incomplete means durable progress and more work. Blocked means waiting for an external condition. Throw for invalid configuration, data conflicts, failed storage or cancellation. Keep `TenantExternalStateCleanupResult` unchanged.
- Invoke tenant-specific callbacks synchronously in `forTenant($tenant, ...)`, restoring the outer import/export bypass on exit. Use the full writer tenant for existing roots and the reconstructed model before creation. A participant's explicitly owned storage operations must constrain the tenant and verify operation ownership. Keep ordinary writes frozen. No bypass in child coroutines, manual RLS changes, synthetic tenant jobs, storage waits inside transactions or SQL locks across the write callback. Use separate short transactions or the package's own committed progress. Release idle relational sessions before waits.

## Identity, layout and publication

| Fact | Use |
|---|---|
| Export `operationUuid` | Stable source namespace for this export across deliveries, including embedded references. The owning package preserves historical namespaces. |
| `archiveIdentity` | Current representation for matching descriptor groups. It can recur across deployments. |
| `$manifest->hash()` | Exact import identity, including source operation and summaries. A restarted command gets a different job UUID. |
| `expectedStaleManifestHash` | Ownership of the abandoned shell during replacement. Never derive it from the incoming archive. |

1. Append `participants` to `TenantArchiveManifest` and its deterministic JSON. Empty list when none. Each ordered entry carries `key`, `version`, `metadata`, `object_count`, `file_bytes` and `largest_file_bytes`. Size facts refer to the actual payloads. One descriptor and file per object. Empty groups have zeros. Allow empty byte streams. Reject negative, inconsistent, duplicate or malformed facts. Expose `participantOrFail(string $key)` for validation and loading. Serialize and validate even empty source participants. Do not require every destination participant to exist in the archive.
2. In `Actions/ExportTenant` capture sorted participant key/version pairs under the leases before dispatch. Carry them on `ExportTenantData` only until a candidate exists. Append an optional expected list to `TenantExporter::export()`. After the committed-manifest shortcut, compare the current pairs once against the dispatch list during production or the candidate’s pairs during publication. Reject a mismatch before doing work. An empty list pins an export with no participants. Null without a candidate lets direct calls use the current set. Never serialize services. Keep versions out of the relational schema fingerprint so destinations can accept other versions. Recomputing archive identity alone cannot detect a removed provider reliably. A first temporary object with a different identity can be regenerated, and publication checks only final groups. The missing provider’s temporary chunks would be silently omitted.
3. Add `TenantArchiveGroup::participant()` as `participants/p-{rawurlencoded key}`. Use `TenantArchiveIdentity::group()` with the source key and stringified source version. The same identity drives temporary writes, candidate checks, `expectedGroups()`, publication and import. Put bytes under `datasets/{exportUuid}/p-{encoded key}/{sequence}`, using the descriptor's 1-based fixed-width sequence. Every unfinished position owns one repeatable path. Sequence avoids ambiguous cursor encodings and overwriting earlier bytes when a participant repeats a cursor. Never use a metadata path as an archive address.
4. Each descriptor is one `TenantArchiveRecord` containing `cursor`, `metadata` and the running `largest_file_bytes` in its row and exactly one completed file descriptor with size, algorithm and checksum. Derive count and total from the verified header sequence and cumulative file bytes. Carry the running maximum from the previous verified record on resume. Require file size ≤ running maximum ≤ cumulative bytes, equality with the size at sequence 1 and no maximum above the manifest's. Check final maximum and totals against the manifest. Reject a summary whose count and maximum cannot cover the declared total using division without overflow. No larger common header or scan of all earlier bodies.
5. Add `participants` to `TenantArchivePublisher::PACKAGE_ROOTS` and the manifest's expected groups. Reuse contiguous sequence validation, protected final tails, verified temporary copies and manifest-last readback. Never list or copy `datasets/` or `files/` during publication. Keep archive retirement responsible for unused operation-owned bytes.

## Export through the group producer

- In `TenantExporter::run()` keep the existing Archived, purge, lease, source position and schema checks. Use the fixed export operation and the same budget after tables and dependency groups. Reuse the checked participants for this delivery. For each, reuse the bounds plan's temporary tail and predecessor logic with the dataset record decoder. Supply null at the beginning or the last verified cursor. Repair only the unfinished tail. Never call a source again for a committed chunk.
- Participants handle any drain before reading their first range and keep the chosen horizon stable across retries. For example, capture unpublished retained history before listing published bundles when a late publication could sort behind a cursor. Retain original expiry on import. Recheck disappearance against authoritative source state. Only a confirmed obsolete source file may be skipped, before the descriptor is written. Carry no progress past an unfinished write. Distinguish a missing source from a failed archive write. A repeated end cursor must return the same completion facts for the operation even after a duplicate production job arrives during publication. Never swallow cancellation. Avoid holding a database cursor open across remote work.
- The writer closure accepts exactly one bulk range or bundle per call. Validate its cursor and metadata first. Use `TenantArchiveFileTransfer::capture()` for existing files. For generated bytes add `captureStream()` using the same counting, hashing, spool and verified upload path. Consume the producer to successful exhaustion before uploading. Adapters check completion before the last generator return and release resources in `finally`. For example, `ClickHouse\Client\Stream` exposes `completed()` and `close()`. Normal iteration alone cannot establish a successful response. Use a logical descriptor name and relative dataset path for generated bytes. Do not permit the callback to outlive `export()`. Check write success and size before publishing the temporary record through `writeObject()`. Advance sequence, cursor and totals only on verified readback.
- Charge descriptor row bytes plus file bytes once on production and import. Charge encoded descriptor bytes on publication. Use checked arithmetic and keep the crossing-object rule. Like Laravel's `chunkById()` callback, false stops work. Here it means this chunk committed and exhausted the delivery budget. Stop even when the chunk looked like the last. Reject another write on an exhausted budget. Return to the same verified tail on retry. On a repair pass with no replacement, remove the invalid temporary tail only when the participant confirms completion.

```php
foreach ($ranges as $range) {
    $chunk = TenantArchiveDatasetChunk::stream(
        ['after' => $range->lastId],
        ['first' => $range->firstId, 'last' => $range->lastId],
        $this->bytes($range),
    );

    if (! $write($chunk)) {
        return TenantArchiveResult::incomplete();
    }
}

return TenantArchiveResult::complete(['through' => $frozenEnd]);
```

- Do not build or publish a candidate while any participant is unfinished. A later pass may revisit earlier participants. They must be able to return the same complete summary from the end cursor or their own source progress without rescanning the dataset. Completion includes the whole dataset even if the last pass writes nothing. Use the producer's verified tail facts directly. A chunk with no payload bytes is distinct from an empty group.

### Source identity in related SQL rows

A SQL checkpoint may refer to a position in the external stream. Both representations need the same export UUID, including after repair. `TenantTableTransformer::export(array $row)` receives no operation. `TenantExporting` fires only on the initial path and cannot safely provide worker state. Keep the existing interface. Add an optional `Contracts/UsesTenantExportOperation` extending `TenantTableTransformer` with `forExport(string $operationUuid): static`. A transformer that needs this returns an operation-bound copy. Resolve it once per affected table production pass, including writer restart, and use it for the existing projection and any file declarations. Never mutate a shared transformer. Pass that instance through `transformForExport()` without a container lookup per row. Other transformers keep the current route. Do not change key, ownership or global-reference matching.

## Import and replacement

1. Keep `preflightImport()` and queued validation read-only. Require every source key in the destination registry, including empty groups. Each participant decides which source versions and sizes it accepts in `validateImport()`. Use the archived version when reading descriptors. Add `TenantImportException::incompatibleDestination()` with a clear remedy for missing or unsupported participants. Keep destination occupancy, corrupt content and storage errors distinct.
2. In `prepareDelivery()` reconstruct the proposed destination and call `validateImport()` for every source entry in its tenant scope, read-only and outside the root lock. For a stale shell, start discard in this delivery so the worker that fences it has checked compatibility. Use the old hash from the writer read. The purger rechecks it under lock and independently resolves the recorded owners. Only unfinished cleanup needs a Discard cursor. Return to Prepare after cleanup for fresh admission. For an absent root only, require `ensureDestinationIsEmpty()` from **every** destination participant, including destination-only registrations. Reject occupied external state on writer evidence. Preserve unrelated memberships and shared data. Never require the old archive.
3. At creation, persist the sorted list of admitted participant keys when nonempty in `import_finalization['participants']` beside any claimed roots, through the same cast and packet check. This identifies the cleanup owners even if the stale manifest is no longer available. It grants no setup permission. Include nonempty dataset groups (`object_count > 0` even for zero bytes) in root admission alongside attached rows, since a generated stream may restore to tenant storage. Empty datasets alone claim no roots. Keep the readiness and attachment rules for `skipped_rows`, `roots` and progress. On exact resume skip emptiness probes, require the admitted participant set for continued writes and reject missing owners before cleanup. Automatic discard must never call a newly registered participant for an old claim. Explicit purge uses the existing ordinary cleaners.
4. Transition Restore → `TenantImportStage::Datasets` → Finalize, bypassing Datasets when all datasets are empty. Preserve skipped counts, reuse `TenantImportCursor::index` and `nextObject` starting at index 0, sequence 1. Increment the index, reset sequence to 1 and drop the predecessor on each group change. Read from the writer and require the exact Provisioning shell and manifest before any participant mutation. Completed or already finalizing shells follow the readiness route even for stale dataset deliveries. Load the full tenant once when required. Do not reopen ordinary scoped writes or grant setup authority to a participant.
5. For each nonempty source group use `TenantImporter::readObject()` and the predecessor header on resume. Set total rows to `object_count`. Require one record and one file per sequence and both cumulative counts equal to its sequence. Validate cursor, metadata, checksum, size and cumulative totals before exposing bytes. Read the recomputed archive address through `TenantArchiveFileTransfer`. Call `import()` synchronously with the verified rewound stream, then close it. Charge the verified descriptor and file once. Only complete advances the cursor. Capture the callback result locally because `readObject()` returns the verified header. Release failed or unfinished chunks and reopen on the next attempt. No relational transaction around external writes.
6. Every participant owns idempotency by tenant, exact manifest hash and stable chunk identity in metadata. Before an external effect, persist or verify its claim using its native store. Distinguish an identical replay from a conflicting object. A fresh command may traverse committed chunks again. Require a durable result before reporting complete. Do not mutate replay-checked SQL columns. A dataset with no chunks still validates and may provide summary facts to the readiness finalizers. Use those finalizers for required setup, including cross-store verification after the last chunk. No activation while work remains.
7. On automatic replacement validate the recorded owners and fence with `TenantPurger::prepareForDestruction()`. During the initial cleanup pass call each claimed participant's `discard()` inside `forTenant()` and `withExternalStateCleanup()`, using the fenced shell's hash. It must tolerate no writes, partial writes and duplicate calls. Remove only state owned by that import. Use the package's own remaining records or cursor for bounded progress. Preserve credentials, root and rows until **all** participant and cleaner work finishes. Apply even to dataset-only failures before setup. The ordinary purge path does not invoke `discard()`. Ordinary cleaners must cover explicit purge, including a failed import.
8. Give each unfinished participant one bounded pass even when a sibling blocks. Save completed keys separately from class-keyed cleaner progress with the readiness plan's locked checkpoint helper. Preserve both progress maps, skipped counts and roots across retries. Return with `initialStageCompleted: false` while any participant is unfinished.
9. Only `roots` or `skipped_rows` authorizes subsequent staging or setup cleanup. On automatic discard validate and run only cleaners implementing `CleansDiscardedImports extends TenantExternalStateCleaner` on the existing tag. Keep resumable cursors and class checkpoints. A restored row can describe a source resource the destination never owned. Opted-in cleaners must limit discard to import-owned work and leave participant cleanup to `discard()`. Explicit purge still runs every cleaner. Delete claimed roots and rows only after cleanup finishes.

## Continuations and failure behavior

Use `blockedBy` on delivery results and `waiting` on the import result for a repeated dataset chunk or unfinished initial cleanup, including the first pass from Prepare. Keep the default immediate path. Share the readiness plan's job concern with `ExportTenantData`. Preserve both export leases, queue selection, the commit position, original `asOf`, overlap/backoff rules and failure limits. No new worker or polling service.

| Outcome | Successor |
|---|---|
| Export committed a crossing chunk or reports more progress | Immediate, same operation, no candidate. Resume from the verified tail. |
| Export blocked | Same operation delayed by `backoff[0]`. |
| Dataset import incomplete or blocked | Delay by `backoff[0]`, repeat the same index and sequence. |
| Completed chunk consumes remaining budget | Advance first, then return an immediate continuation without opening another payload. |
| Discard still in its initial cleanup pass | Delay as in the readiness plan even when progress was made. |
| Participant or transfer exception | Keep prior verified output and the original job cursor. Preserve native retry and cancellation. |

Use `blockedBy` only for blocked outcomes. Track the first blocker by stable participant key (distinct from cleaner classes), reset on a pass without a blocker or on a different blocker, and dispatch before warning. Use the existing timeout threshold and exponential spacing. Do not change ordinary purge logging or duplicate its doubling tests. An incomplete export pass without a cursor advance must have made durable participant progress. Otherwise return blocked and delay, avoiding a hot loop.

## Verification and docs

Follow the [shared verification commands](2026-12-21-1248-tenancy-archive-bounds.md#verification-and-documentation). Extend existing tests with a small tagged fixture, a real disk, and a stream that throws after yielding bytes. Exercise the ordinary service provider, tenant scope and queue jobs. Include a representative native integration for scoped reads and cleanup under PostgreSQL RLS. No requirement for a new external service in Tenancy's unit suite.

| Tests | Behavior |
|---|---|
| `DataOperationPreflightTest`, manifest and path tests | Stable ordering and duplicate registration, empty group with metadata, unsupported version, compatible different version, unknown key, encoded path segments, changed identity and malformed counts. No inventory in the manifest. |
| `TenantExporterTest` | Existing file then generated range, budget of one and a final pass with no writes. Remove the first source, interrupt the second stream, retry without rereading the first and check summary and cursor. Repair an interrupted temporary descriptor and reject a foreign final one. Add a `datasets/` payload to the row attachment test that checks publication skips payload listings. With only a one-object root and one temporary dataset chunk, remove the provider before the next delivery and require failure before any rewrite or publication. Reject a version change at candidate publication. |
| `TenantImporterTest` | Incompatible destination protects the old shell. Destination-only occupancy blocks a fresh shell. Corrupt bytes never reach a participant. Require restored references before the first dataset `import()` call. Block after one completed chunk. Restart with a fresh command and verify the participant receives that chunk again with the same manifest hash. A participant exception leaves the shell Provisioning. Retry from the delivery’s original cursor and verify the same chunk is offered again. Keep setup and activation pending until success. No replay after setup. |
| `TenantPurgerTest` | Two owners with different progress, blocked discard after partial import, credentials still present, missing or added registration, same-hash interruption and resumed cleanup using the old hash. Verify participant-only claims skip cleaners, storage and setup run opted-in cleaners only, and explicit purge retains all cleaners. |
| Existing queue tests | Extend `ExportTenantTest` and continuation assertions for declarations through production, including an empty set, handoff to the candidate, immediate vs delayed outcomes and blocker identity changes. Preserve prior lease-loss, listener cancellation and no-participant paths. |
| Composition | Verify the same export UUID reaches `forExport()` and the participant across deliveries, writer restart and repair. Check the projected row uses the bound transformer. Check visibility of scoped owners, closed streams, cancellation, no active SQL transaction on remote I/O and object/byte charging without timing assertions. |

Update `src/docs/tenancy.md` at Data Operations, Export and Import, and Purge. Show a tagged audit participant with a bounded keyset range, lazy stream, completion metadata, a replay check and cleanup. Explain read-only validation, who owns expiry, how to resume and when a job waits. Document the distinction between source identity and import ownership. Keep consumer-specific schemas, provider code and business guarantees with the owning package. Check framework and downstream command callers, manifest fixtures, service providers and transfer tests. Review the four plans together for stale comments, docs, redundant guards and unnecessary test machinery before implementation signoff.
