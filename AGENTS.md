# Hypervel Components Agent Guide

## Background

Hypervel is a greenfield PHP framework built for Swoole. Question any design regardless of churn. Learn from upstream fixes and tests. Never preserve Laravel APIs for parity. Do not build or document backwards compatibility with earlier Hypervel code or stored state.

- **LLM-first.** Give agents one explicit, statically checkable way to do each task. Expose dependencies, effects and lifetimes. Remove hidden magic and shortcuts for human convenience. Treat file, directory and identifier names as context. Fail early with a clear correction.
- **Swoole-first.** Maximize throughput and bound worker memory. Prepare stable work once. Isolate concurrent requests and jobs through failure and cancellation. Measure hot paths. Protect correctness and security.
- **Opinionated.** Prefer concrete implementations. Require a real use for every abstraction or extension point.

**All implementers and reviewers, including review bots, must apply these principles to every bug or limitation.** Verify the failure and trace related paths. Would a deeper design change prevent the whole class of mistakes? Recommend the simplest complete fix at the layer that owns the behavior. Distinguish design ideas from proven defects.

Read this file in full before starting work. If automatic loading or a file read is incomplete, read the missing sections in smaller chunks.

## Required reading

Implementers, reviewers and agents giving second opinions must also read each applicable guide in full, one at a time, from this checkout. After a compaction during implementation or code review, reread this file and the applicable guides. During investigation or planning, wait until implementation or review begins.

| Work | Required guide |
| --- | --- |
| All code, including tests, and static analysis | [Code conventions and static analysis](docs/agents/code-conventions.md) |
| Any PHP outside tests, and tests of service or state lifetimes | [Services and worker state](docs/agents/runtime.md) |
| Running, writing or reviewing tests | [Testing Hypervel](docs/agents/testing.md) |
| Ports, upstream updates and decisions about public contracts or upstream adaptations | [Porting upstream packages and updates](docs/agents/porting.md) |

These reading requirements also apply to consumers following Hypervel conventions, including `apps/` and `packages/`. Repository paths, commands, test layout and porting workflows are specific to components.

**External contributions:** When preparing an issue or pull request as an external contributor, read `src/docs/contributions.md` in full and follow its requirements. This does not apply to maintainer-directed work.

**Agent workflow:** This guide assumes two agents: an implementer and an independent peer providing second opinions and code review. Without a peer, replace each required second opinion with a concise, plain-language explanation of the issue and recommended solution to the owner, and wait for approval. Replace peer code review with a full self-review after implementation.

## Mental Model

When working on Hypervel, start from this frame:

- **Development monorepo:** Applications install individual subtree-split packages, never `hypervel/components`. Root `composer.json` and `package.json` metadata is development-only. Determine installed-application behavior from the relevant package manifests and the application's dependencies and discovery settings.
- **Database connections are driver-neutral.** `ConnectionInterface` and `Connection` support custom drivers registered through `DB::extend()`, including non-PDO transports.
- Hypervel is not request-per-process PHP — workers are long-lived, and PHP state does not disappear after each request.
- Singletons, static properties, manager registries, callbacks, config, and cached metadata can persist for the worker lifetime.
- Per-request state must live in coroutine-scoped storage (CoroutineContext), not process-global state.
- Hyperf source can be useful for Swoole/coroutine behavior, but Hyperf container/config/listener patterns are not the target architecture.
- Laravel's rate limiter lives under `Illuminate\Cache`; Hypervel's canonical implementation is the dedicated `hypervel/rate-limiter` package under `Hypervel\RateLimiter`. It uses typed policies and dedicated atomic stores and has no `Hypervel\Cache` alias or primitive counter API. Use this package directly when porting rate-limited Laravel code.

## Repository Layout and Commands

Always run framework commands from the repository root. This is the directory that contains this `AGENTS.md`, the root `composer.json`, `phpunit.xml.dist`, `phpstan.neon`, `src/`, and `tests/`.

Key paths:

| Path | Description |
|------|-------------|
| `src/docs/` | Hypervel documentation and the source for the `hypervel/docs` package. |
| `src/framework/` | Composer metadata for `hypervel/framework`, the metapackage that installs the standard framework components. Published to its own read-only split repository. |
| `src/testbench/` | Hypervel's testbench package (port of `orchestra/testbench`). Contains `TestCase`, attributes (`WithConfig`, `WithMigration`), and bootstrap logic. Part of the monorepo, not a vendor dependency. |
| `src/testbench/hypervel/` | Committed Hypervel app skeleton. On bootstrap, testbench clones this to a disposable temp directory (`/tmp/hypervel-components-testbench-{token}-{pid}/`) and points `BASE_PATH` at the clone — tests that write files under `BASE_PATH` (generated providers, migrations, fixtures, etc.) hit the temp copy, not this committed path. The clone is deleted on shutdown and stale copies from crashed runs are cleaned up. Testbench also exports `TESTBENCH_BASE_PATH` so subprocesses can locate the active runtime. |
| `src/testbench/workbench/` | Committed shared test fixtures (NOT cloned). Subdirs are psr-4-mapped from the monorepo root as `Workbench\App\*`, `Workbench\Database\Factories\*`, `Workbench\Database\Seeders\*` so multiple tests can reuse the same models/factories/seeders without redefining them. Not the runtime app — that's the disposable clone of `src/testbench/hypervel/`. |
| `skeletons/` | Application skeletons and starter kits, each published to its own read-only split repository. `hypervel/` is the base application skeleton; `react-starter-kit/` is the React starter kit. |
| `docs/agents/` | Read `performance-audits.md` for performance investigations, audits and benchmarking. Use `porting-hyperf.md` for Hyperf ports. |
| `docs/todo.md` | Tracked gaps and improvements worth doing. |

## Change Workflow

### Classify the change

Before editing, identify the work as one of:

- A framework bug fix.
- A framework enhancement.
- An update from an existing package's upstream.
- A new package port.

This determines which upstream source and tests to compare. Incremental updates from an existing upstream follow the workflow below together with the applicable [porting policy](docs/agents/porting.md#policy) and [rules](docs/agents/porting.md#porting-rules). New package ports follow the full workflow under [Porting Packages](docs/agents/porting.md#porting-packages). Bug fixes and enhancements follow the workflows below. In every case, read the package `README.md`, `DIFFERENCES.md` (when present), and the relevant Hypervel source and tests before editing.

### Incremental upstream updates

When bringing an existing upstream feature, fix, or API change into Hypervel:

1. Find the originating implementation pull request and any corresponding documentation pull request. Use them to understand the reason for the change and identify the complete set of files changed when it was introduced.
2. Inspect every file changed by those pull requests, including source, contracts, tests, fixtures, configuration, package metadata, and documentation. Search the current upstream branch for the added symbols as well, since later changes may have introduced additional consumers or coverage.
3. Treat the historical pull-request diffs as discovery and history only. Port the actual source, tests, and documentation from the current checked-out upstream default or development branch. Follow-up fixes and documentation improvements may have changed the final implementation or coverage.
4. Compare that current upstream surface with the Hypervel implementation and apply the approved Hypervel adaptations under [Porting Packages](docs/agents/porting.md#porting-packages). If the upstream feature has no user-facing documentation, add proportionate Hypervel documentation at its natural public surface.

### Audit changes during modification and code review

Apply the [design principles](#background) and check for overengineering and avoidable [performance and scalability costs](#performance).

Modifying code is an implicit assessment of it. Whenever you edit a method, move code, copy a file, or port from upstream, check what you touch for:

- Lifetime classification for any container-buildable class you add, port, or whose mutable state you change — see [Container](docs/agents/runtime.md#container).
- Hardcoded values that should be derived (namespaces, defaults)
- Defensive code that masks bugs
- Conventions that diverge from how the framework actually does it
- Deprecated APIs or dated patterns
- Issues in the code right next to what you're changing

Anything found follows When to Stop and Report — "the task didn't ask me to fix that" and "I copied it verbatim" are not reasons to stay silent. The trigger is modification or code review; files read only for context don't need a line-by-line audit.

### Framework bug fixes

1. Reproduce the bug with the smallest useful test.
2. Trace the exact failing code path and identify the root cause before changing source.
3. Establish the intended behavior from Hypervel’s contract and check upstream where it defines that behavior.
4. Seek a second opinion before implementing a fix if it changes what callers are entitled to rely on, requires owner approval, or leaves a consequential design choice unresolved.
5. Fix the underlying defect — never add a workaround for incorrect framework code.
6. Ensure the regression suite catches the bug. Reuse the reproducing test or extend existing coverage where practical.
7. Check types, the public API contract, coroutine isolation, and worker-lifetime state around the changed code.
8. Complete the verification workflow below.

### Framework enhancements

1. Read the related Hypervel APIs and tests. Check Laravel or the package upstream for an established public API and behavior.
2. Decide which state is local, coroutine-scoped, or worker-scoped before writing code — see [Coroutine and Worker-Lifetime State](docs/agents/runtime.md#coroutine-and-worker-lifetime-state).
3. Choose the clearest checkable API for the task. Apply the [design principles](#background) even when the feature comes from upstream.
4. Test the public behavior, failure paths, coroutine isolation, and cleanup the feature needs.
5. Complete the verification workflow below.

### Verification

**Run verification commands sequentially** — Never overlap formatting, static analysis or tests. Wait for each command to finish before starting another. A tool’s built-in parallelism, such as ParaTest workers, is fine.

Do not routinely run formatting or PHPStan during edits. Run targeted PHPStan earlier only when investigating a typing issue or when its feedback is needed to guide implementation.

At the end of a coherent implementation slice, run `composer analyse` and any outstanding tests needed to verify the changed behavior and affected callers. Use PHPUnit for one test file or `composer test:parallel -- --processes=4` for multiple files, selecting the relevant files or using `--filter`. Reuse passing results unless subsequent changes invalidate them.

Run `composer lint:fix` before a scheduled code review or commit checkpoint, not after individual changes within a batch.

Run only the local tests needed to give strong confidence in the change. Leave full suites and CI matrices to CI, unless a specific unresolved issue requires broader local testing.

After a failure or review correction, fix the cause, repeat only checks affected by the correction, and finish any outstanding verification. Do not restart the entire sequence merely because another review round occurred.

## Development Conventions

Apply the Working rules and Avoid overengineering rules to all work. Apply the [Code conventions](docs/agents/code-conventions.md#code-conventions) to new and ported code. Follow [Porting Packages](docs/agents/porting.md#porting-packages) for upstream changes and `docs/agents/porting-hyperf.md` for Hyperf ports. Avoid unrelated style changes.

### Working rules

- **Never use subagents without explicit user consent** — Do not spawn or delegate work to subagents unless the user explicitly requests or approves their use.
- **One change at a time** — Work on one coherent change at a time. Sequence dependent edits, and review the complete affected behavior across files before considering the change finished.
- **Never use Write to overwrite files** — always use Edit for targeted updates.
- **Always use `cp` to copy files and `mv` to move/rename** — never read → write new version → delete old version.
- **Copy before splitting** — When a new file or class is primarily extracted from existing code, use `cp` to copy the primary source first and then update the copy rather than rebuilding it from individual pieces. Copy any additional blocks, including comments and docblocks, into the destination before removing them from their source.
- **Grep broadly — never assume a subdir** — when searching for any symbol, class, method, or pattern, grep across the whole `src/` (or `tests/`) tree, not a specific package subdir. Assumptions about where something lives produce false negatives.
- **Read the source before describing behavior** — never state how code behaves from memory or Laravel assumptions. Hypervel's coroutine runtime breaks many Laravel assumptions; if you haven't read the relevant source, read it first.
- **Swoole references** — Use the [official Swoole documentation on GitHub](https://github.com/swoole/docs/tree/main/public/en). Do not use OpenSwoole documentation: the runtimes have diverged.
- **Treat past owner decisions as context, not constraints** — Previous owner approvals and completed plans explain history but do not determine the best design today. Never retain or reject a design merely because it was previously approved; decide from current requirements, code, and evidence.
- **Remove what only adds a second or looser way** — If removing something loses no end capability and only forces a different, better way of doing it, remove it. This needs no owner approval. Keep an error that names the replacement. Bring a removal to the owner only when it takes away something an application can do.
- **Treat all documentation as context, not authority** — User docs in `src/docs/` are ported from Laravel and can retain patterns that don't fit Hypervel's Swoole or coroutine architecture, and any doc or README can go stale. Verify documented usage against current code and requirements; if it conflicts with good design, fix the doc rather than compromising the codebase to match it.
- **Revert failed attempts immediately** — when a fix doesn't work, revert it before trying another approach. Don't leave experimental code in place.
- **Check dependency versions before adding them** — Before adding a package dependency to the root `composer.json`, check Packagist for the latest compatible stable version. The root `composer.lock` is intentionally untracked; run `composer update` after adding or merging dependency changes, do not treat an outdated local lock as a repository defect, and never commit it.
- **Declare only real dependencies** — Declare packages used directly by the code or needed for a supported installation. Do not add dependencies merely to complete the list. Add a polyfill only when neither the minimum PHP version nor an existing requirement provides the feature.
- **Keep Composer metadata functional** — Declare an `ext-*` requirement only when the extension is not guaranteed by Hypervel's minimum PHP version. Add a `suggest` entry only when installing that package enables a concrete, documented feature; conditional interoperability, class-string references, tests, or metadata completeness do not qualify.

### Documentation

- **Use one source of truth** — Put all user documentation in `src/docs/`. Package READMEs are intentionally minimal, not a second documentation surface, and must not duplicate user documentation.
- **Write user documentation in Laravel-docs prose** — Use the simple, direct, human-friendly style of first-party Laravel documentation. Before drafting, read and match the surrounding prose; for new pages, use `src/docs/processes.md` as a style reference. Explain how to use the API in natural prose and examples. Only include implementation details when they affect how the reader must use it. Before finishing, remove repeated guidance, unnecessary caveats, and explanations already clear from the example.
- **Keep the Laravel porting guide current and focused** — Whenever a framework change means existing Laravel application or package code, configuration, integrations, or data require adaptation or a compatibility check, update `src/docs/porting-from-laravel.md` in the same change. Before adding an entry, ask: “What existing Laravel usage would someone port incorrectly without this entry?” Purely additive, opt-in enhancements belong in feature documentation, not this guide. An enhancement that also changes compatibility qualifies because of that difference, not because it adds functionality. Do not document bug fixes, internal implementation differences, performance work, incidental source drift, or narrow edge cases unless they change what a porter needs to do. For example, a signature change on a rarely overridden protected method usually needs only an entry in the package's `DIFFERENCES.md`. Briefly identify the affected usage and required action or risk, then link to the relevant canonical documentation instead of repeating its detail. The guide is a high-signal starting context for humans and LLMs, not an exhaustive framework diff or feature catalogue. Treat its context size as a design constraint, and remove stale or duplicated guidance whenever editing it.

#### Package READMEs and DIFFERENCES.md

Use this layout in `src/{package}/README.md`, omitting list items that do not apply (and omitting the list altogether when none apply):

```markdown
# Hypervel {Name}

{One-sentence description of the package.}

- Documentation: https://hypervel.org/docs/{documentation-slug}
- Differences from upstream: [DIFFERENCES.md](DIFFERENCES.md)
- Upstream: https://github.com/{vendor}/{package}

This package is published as a read-only subtree split. Submit issues and pull requests to [hypervel/components](https://github.com/hypervel/components).
```

When a package tracks multiple upstream repositories, list them as indented bullets under `- Upstream:`. Keep package-specific sections such as `## Known Issues`, `## Architecture`, or licensing/maintainer notes in `README.md` rather than moving them into `DIFFERENCES.md`.

Do not add a documentation link merely for completeness. Omit it when there is no meaningful user-facing documentation page for the package.

Do not add upstream links for inspiration or historical lineage. Omit them when the Hypervel package is maintained independently and is not expected to track upstream changes.

Put deliberate, lasting public contract differences in a separate `src/{package}/DIFFERENCES.md` file with the heading `# Differences from upstream` and a bullet list of entries, linked from `README.md` as `[DIFFERENCES.md](DIFFERENCES.md)`. Bug fixes, correctness or safety fixes, performance improvements, and internal implementation differences do not qualify merely because they make Hypervel behave differently from upstream. Omit `DIFFERENCES.md` and its README link when no entries apply.

When porting upstream updates, keep `DIFFERENCES.md` accurate for the code being examined: add missing public-contract differences, correct stale descriptions, and remove entries that no longer qualify. Briefly explain the affected usage, why it differs, and the Hypervel equivalent where applicable. Apply this equally to first-party and third-party upstreams; link to detailed documentation rather than repeating it.

Documented differences record current decisions, not permanent requirements. Preserve supported enhancements, but reassess limitations when upstream changes or a clean, performant implementation make them unnecessary.

### Avoid overengineering

Build complete, long-term solutions, not MVPs or local workarounds. A broad change is correct when the root cause is in shared code, but every added mechanism must solve a real problem.

- **Do not add behavior to guard against unsupported API use.** Before adding defensive code, show that normal supported use actually behaves incorrectly and causes meaningful harm. Behavior that is only possible or surprising when an API is used outside its contract is not a bug.
- **Weigh machinery against real-world impact.** Rare-but-real failures with serious impact (such as corruption, leaks, or wrong results in supported workflows) must be fixed. Do not build complex machinery or add hot-path cost for rare, low-impact edge cases that do not earn it — prefer a simpler design or a clear fail-fast boundary, and raise the tradeoff with the owner if one remains.
- Prefer the simplest existing Hypervel API, PHP feature, or database constraint. Do not duplicate framework behavior with package-owned machinery.
- Do not add a new mechanism merely because it sounds robust, flexible, or potentially useful — for example, a registry, retry loop, configuration option, or extension point. It must solve a verified problem, meet a clear approved requirement, support a clearly likely need whose shape is understood even before its first use, or remove greater complexity elsewhere. Do not add generic flexibility for hypothetical consumers.
- Do not add machinery to preserve invariants across deliberate Laravel-style escape hatches such as `withoutEvents()`, raw builders, raw SQL, disabled middleware, or direct transport access unless the public contract explicitly promises that behavior.
- For a suspected coroutine race, identify the shared state, which supported calls can overlap in the same worker, and what goes wrong when they do. A `parallel()` test can demonstrate the failure. Before adding synchronization, establish how an application reaches that overlap. For other worker-lifetime concerns, identify what persists between operations and what harm that causes.
- Fix related symptoms in the lowest shared layer that owns the behavior instead of adding separate defensive paths. The size of the resulting change is not a reason to patch around the defect.
- Avoiding overengineering never justifies an incomplete fix, weaker correctness, missing security or isolation safeguards, or deferring a worthwhile improvement.

## Performance

For every Hypervel change, including upstream ports, actively look for and apply worthwhile performance improvements in the code you design, modify or review. Ask what a warm worker must do for the next request or job. Eliminate unnecessary work, prepare stable decisions once and supply live values at execution. Compare changes to the API and implementation on their merits. Preserve existing optimizations and remove shortcuts that the underlying design makes redundant.

- **Count repeated work.** Trace the caller through cleanup. Count work per request, query, row, attribute or listener. Check growth with input size, unbounded work, query plans and indexes, allocations, serialization, round trips and retained memory.
- **Remove unnecessary steps.** Skip empty pipelines and conversions. Let producers supply the representation readers need. Pass resolved values down instead of repeating lookups. Preserve callbacks, errors and cleanup.
- **Decide once.** Parse fixed options at registration or first use. Reuse instructions for applying metadata when caching reflection alone still leaves repeated interpretation. Check for early loading, construction or exceptions. Preserve container lifetimes, contextual bindings, callbacks and swaps. Reuse how to resolve a value without freezing the result.
- **Avoid copying growing arrays.** Repeated copies can make a loop quadratic. Update data where it lives. Avoid holding a PHP element reference across callbacks that copy the array. The copy shares that element.
- **Share work across a batch.** Deduplicate keys and group compatible reads. Reduce database, Redis and network calls before adding concurrency. Preserve ordering, duplicates, identity, streaming and partial failure behavior. Account for memory and pool pressure. For parallel I/O, check session ownership, callback order, atomicity and cancellation.
- **Check teardown.** Look for cycles, closures capturing requests, repeated context scans and deferred work. Release the previous payload before waiting for the next one. Release only resources the operation still owns. See [Coroutine and Worker-Lifetime State](docs/agents/runtime.md#coroutine-and-worker-lifetime-state).
- **Prefer one implementation.** If specialization pays, choose the path once where possible and share behavior. If a shortcut stops applying, resume from work already done to avoid repeating queries or callbacks. Verify optimized and general paths against the public contract, including types, keys, order, supported overrides, exceptions and side effects. Reuse existing tests.

| Proposed cost | What justifies it |
| --- | --- |
| Local change with no new state, path or API | A repeatable gain on real inputs can justify even a small change on a frequent path. |
| More startup work or retained memory | Show where reuse recovers the cost. Include first use, memory across workers and short-lived commands. |
| Cache, second path or slower fallback | Show a repeatable benefit on a frequent or growing path over the simplest correct alternative. Include lookup, rebuild and miss costs and how paths stay in sync. |
| Less dynamic configuration | Establish which real uses change and how callers express them. |
| Narrower extension point | Weigh actual use against duplication, invalidation and fallback costs. |
| New API or result contract | If speed alone motivates it, require a substantial measured gain unavailable internally. |

Follow [When to Stop and Report](#when-to-stop-and-report) and [Porting Packages](docs/agents/porting.md#porting-packages) for second opinions and approvals. Never trade correctness, isolation, cancellation or resource ownership for speed.

## When to Stop and Report

For bug fixes, follow step 4 under Framework bug fixes. Report public API changes in the final summary. Get owner approval for losses of capability, changes to application migrations, meaningful performance regressions, weaker guarantees and actions that require authorization. Do not ask again for something the owner already approved. Escalate unresolved peer disagreements and consequential tradeoffs the requirements do not settle.

- **Investigate performance regressions** — Before accepting or escalating any performance or scalability regression, both agents must read [`docs/agents/performance-audits.md`](docs/agents/performance-audits.md) if not already read since their last compaction, and apply its principles to find a solution that avoids the regression. Escalate only if the best consensus solution still involves a meaningful regression, with evidence and the alternatives considered.
- **Investigate anything unusual** — missing dependencies, logic needing special consideration, things that don't make sense for Hypervel, etc. Investigate the cause and impact before acting. Do not dismiss concerns as theoretical without investigation. If no supported, realistic path or meaningful harm is found, do not present it as a defect or add machinery to address it.
- **Do not defer work without owner authorization** — do not remove functionality or substitute stubs or TODOs for implementation unless the owner authorizes it. Adding an item to `docs/todo.md` should be rare and requires explicit owner approval for that item. Preserve existing TODO comments unless their underlying work is verified complete or the owner directs otherwise. If blocked, reach consensus on a complete solution through a second-opinion loop with your peer agent.
- **Investigate source code bugs** — trace the root cause of bugs found in Hypervel or ported upstream code, including bugs exposed by PHPStan or tests. Upstream bugs must be fixed, not ported as-is.
- **Trace upstream differences before calling them bugs** — a difference from Laravel or an upstream package is not proof that Hypervel is wrong, and matching upstream is not proof that Hypervel is correct. A verified Hypervel defect remains a defect when upstream has the same problem.
- **Do not work around incorrect existing code to avoid churn** — if work exposes incorrect types, wrong logic, missing methods/classes, or other real defects in existing Hypervel code, fix the underlying code instead of adding compatibility hacks or local workarounds to sidestep the problem. Prioritize correctness and code quality over keeping the change small.
- **Never weaken or drop tests to work around source issues** — never delete, skip, loosen assertions, or alter tests to make them pass against flawed source code. The test is the spec; the source gets fixed. For type errors specifically, [When tests expose source code type errors](docs/agents/testing.md#when-tests-expose-source-code-type-errors) covers how to identify the correct type.
- **Never dismiss issues as “out of scope” or “pre-existing”** — Investigate issues you encounter. Address every verified issue (see “Investigate anything unusual” above) and clearly worthwhile improvement during the current work, regardless of its relationship to the original task. Only the owner may authorize deferral.

Cover all applicable second-opinion requirements for worker-lifetime state, caching, mutators, and performance in one second-opinion loop per coherent change. Revisit it if the design changes materially or new risks emerge.

### Handling failing tests

- **Investigate tests broken by your changes before updating them.** When an implementation change causes a previously passing behavioral test to fail, treat the test as evidence of a contract or missed edge case. Trace what it protects through the tested code, callers, upstream source/tests, and relevant history. Before changing the test, reach consensus with your peer agent through a second-opinion loop that the behavior change is correct, including its effects on callers and edge cases.
- **Easy fixes** (namespace typos, missing return types, a missed namespace update, etc.) — fix and continue.
- **Non-trivial failures** (behavioral changes, test logic issues, unclear root causes) — trace the failure to its cause before changing the code or test. Investigate all failures thoroughly — don't assume a failure is caused by your change without confirming it.
- **Do not skip or remove tests except under the rules below.** Never comment out, skip, or avoid porting a test because the required functionality is missing. If Hypervel should support it, follow Framework bug fixes or Framework enhancements. If support is unclear, reach agreement with your peer first. Keep every applicable upstream test, even if it seems redundant, including for redesigned components. When a deliberate architectural or API difference requires adapting a test, preserve its original intent and coverage. Exclude a test only when the behavior it protects is intentionally unsupported or genuinely inapplicable to Hypervel. Remove tests for the approved unsupported features listed under [Porting Laravel Tests](docs/agents/porting.md#approved-unsupported-features) without asking. For any other exclusion or removal, reach consensus through a second-opinion loop on what the test covers and why removal is justified.
