# Hypervel Components Agent Guide

## Background

Hypervel is a greenfield PHP framework built for Swoole. Treat existing implementations as evidence of capabilities and use cases. Question any design, including inherited Hypervel and Laravel architecture, regardless of churn. Coding standards still apply. Learn from upstream fixes and tests. Never preserve Laravel APIs for parity. Do not build or document backwards compatibility with earlier Hypervel code or stored state.

- **LLM-first.** Agents are the primary authors of application code. Hypervel is designed for them. People direct the work and review the code. When agent reliability conflicts with brevity or familiarity, choose reliability. Give agents one explicit, statically checkable way to do each task. Expose dependencies, effects and lifetimes. Remove hidden magic and shortcuts for human convenience. Treat file, directory and identifier names as context. Fail early with a clear correction.
- **Swoole-first.** Maximize throughput and bound worker memory. Prepare stable work once. Isolate concurrent requests and jobs through failure and cancellation. Measure hot paths. Protect correctness and security.
- **Immutable configuration.** Set worker-wide configuration during boot, before first use, and leave it unchanged. Question APIs that rebuild shared services after configuration changes.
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
| Writing or reviewing public documentation | [Public documentation](docs/agents/public-documentation.md) |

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
- Use `hypervel/rate-limiter` under `Hypervel\RateLimiter` for rate limiting. It provides typed policies and dedicated atomic stores.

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
| `docs/agents/` | Read `performance-audits.md` for performance investigations, audits and benchmarking. |
| `docs/todo.md` | Tracked gaps and improvements worth doing. |

## Change Workflow

### Classify the change

Before editing, identify the work as one of:

- A framework bug fix.
- A framework enhancement.
- An update from an existing package's upstream.
- A new package port.

Read the package `README.md` and the relevant Hypervel source and tests before editing. Apply the [porting guide](docs/agents/porting.md) to both new ports and incremental updates.

### Incremental upstream updates

1. Find the originating implementation pull request and any corresponding documentation pull request. Use them to understand the reason for the change and identify the complete set of files changed when it was introduced.
2. Inspect every file changed by those pull requests, including source, contracts, tests, fixtures, configuration, package metadata, and documentation. Search the current upstream branch for the added symbols as well, since later changes may have introduced additional consumers or coverage.
3. Review the current upstream implementation, tests and documentation. Identify capabilities, fixes and optimizations worth adopting under [Hypervel’s design principles](#background).
4. Choose the best Hypervel design for each adopted capability. Preserve applicable upstream test coverage, adapting it to Hypervel’s APIs and architecture. Document user-facing behavior.

### Audit changes during modification and code review

Apply the [design principles](#background) and check for overengineering and avoidable [performance and scalability costs](#performance).

Modifying code is an implicit assessment of it. Whenever you edit a method, move code, copy a file, or port from upstream, check what you touch for:

- Lifetime classification for any container-buildable class you add, port, or whose mutable state you change — see [Container](docs/agents/runtime.md#container).
- Hardcoded values that should be derived (namespaces, defaults)
- Defensive code that masks bugs
- Conventions that diverge from how the framework actually does it
- Deprecated APIs or dated patterns
- Issues in the code right next to what you're changing
- **Trace failure paths through refactors.** Check which operations can fail, including setup and cleanup, which guards cover them, and what still needs to happen after failure. Never infer success or absence from a result that can also mean an error.
- **Verify guarantees end to end.** Check the final observable result across every affected supported path, including after transformations, serialization and storage. When bypassing a layer, identify its guarantees and verify they still hold, including validation, size limits, locking and error handling.

Anything found follows When to Stop and Report — "the task didn't ask me to fix that" and "I copied it verbatim" are not reasons to stay silent. The trigger is modification or code review; files read only for context don't need a line-by-line audit.

### Framework bug fixes

1. Reproduce the bug with the smallest useful test.
2. Trace the exact failing code path and identify the root cause before changing source.
3. Establish the intended behavior from Hypervel’s contract and check upstream where it defines that behavior.
4. Seek a second opinion before implementing a fix if it changes what callers are entitled to rely on, requires owner approval, or leaves a consequential design choice unresolved.
5. Fix the underlying defect — never add a workaround for incorrect framework code.
6. Ensure the regression suite catches the bug. Reuse the reproducing test or extend existing coverage where practical.
7. Check types, the public API contract, coroutine isolation, and worker-lifetime state around the changed code.

### Framework enhancements

1. Read the related Hypervel APIs and tests.
2. Decide which state is local, coroutine-scoped, or worker-scoped before writing code — see [Coroutine and Worker-Lifetime State](docs/agents/runtime.md#coroutine-and-worker-lifetime-state).
3. Choose the clearest checkable API for the task. Apply the [design principles](#background) even when the feature comes from upstream.
4. Test the public behavior, failure paths, coroutine isolation, and cleanup the feature needs.

## Development Conventions

Apply the Working rules and Avoid overengineering rules to all work. Apply the [Code conventions](docs/agents/code-conventions.md#code-conventions) to new and ported code. Avoid unrelated style changes.

### Working rules

- **Never use subagents without explicit user consent** — Do not spawn or delegate work to subagents unless the user explicitly requests or approves their use.
- **One change at a time** — Work on one coherent change at a time. Sequence dependent edits, and review the complete affected behavior across files before considering the change finished.
- **Never use Write to overwrite files** — always use Edit for targeted updates. This rule does not apply when replacing an inherited public page under Hypervel’s public documentation guide.
- **Always use `cp` to copy files and `mv` to move/rename** — never read → write new version → delete old version.
- **Copy before splitting** — When a new file or class is primarily extracted from existing code, use `cp` to copy the primary source first and then update the copy rather than rebuilding it from individual pieces. Copy any additional blocks, including comments and docblocks, into the destination before removing them from their source.
- **Grep broadly — never assume a subdir** — when searching for any symbol, class, method, or pattern, grep across the whole `src/` (or `tests/`) tree, not a specific package subdir. Assumptions about where something lives produce false negatives.
- **Read the source before describing behavior** — never state how code behaves from memory or Laravel assumptions. Hypervel's coroutine runtime breaks many Laravel assumptions; if you haven't read the relevant source, read it first.
- **Swoole references** — Use the [official Swoole documentation on GitHub](https://github.com/swoole/docs/tree/main/public/en). Do not use OpenSwoole documentation: the runtimes have diverged.
- **Treat past owner decisions as context, not constraints** — Previous owner approvals and completed plans explain history but do not determine the best design today. Never retain or reject a design merely because it was previously approved; decide from current requirements, code, and evidence.
- **Remove what only adds a second or looser way** — If removing something loses no end capability and only forces a different, better way of doing it, remove it. This needs no owner approval. Keep an error that names the replacement. Bring a removal to the owner only when it takes away something an application can do.
- **Verify documentation against the implementation and current requirements.** Correct outdated guidance.
- **Revert failed attempts immediately** — when a fix doesn't work, revert it before trying another approach. Don't leave experimental code in place.
- **Check dependency versions before adding them** — Before adding a package dependency to the root `composer.json`, check Packagist for the latest compatible stable version. The root `composer.lock` is intentionally untracked; run `composer update` after adding or merging dependency changes, do not treat an outdated local lock as a repository defect, and never commit it.
- **Declare only real dependencies** — Declare packages used directly by the code or needed for a supported installation. Do not add dependencies merely to complete the list. Add a polyfill only when neither the minimum PHP version nor an existing requirement provides the feature.
- **Keep Composer metadata functional** — Declare an `ext-*` requirement only when the extension is not guaranteed by Hypervel's minimum PHP version. Add a `suggest` entry only when installing that package enables a concrete, documented feature; conditional interoperability, class-string references, tests, or metadata completeness do not qualify.

### Documentation

- **Use one source of truth** — Put all user documentation in `src/docs/`. Package READMEs are intentionally minimal, not a second documentation surface, and must not duplicate user documentation.
- **Follow the [public documentation guide](docs/agents/public-documentation.md).** Write new pages and replacements for inherited pages from scratch. Check older and upstream docs afterwards for missed use cases. Make routine corrections in place.
- **Document Hypervel’s behavior** in the relevant feature docs. Explain non-obvious constraints in code where they matter. Don’t catalogue differences from other frameworks or leave comments for omitted APIs.
- **Keep the Laravel porting guide focused** on how to port an application or package safely. Link to feature docs for API details.

#### Package READMEs

Use this layout in `src/{package}/README.md`, omitting list items that do not apply (and omitting the list altogether when none apply):

```markdown
# Hypervel {Name}

{One-sentence description of the package.}

- Documentation: https://hypervel.org/docs/{documentation-slug}
- Upstream: https://github.com/{vendor}/{package}

This package is published as a read-only subtree split. Submit issues and pull requests to [hypervel/components](https://github.com/hypervel/components).
```

When a package tracks multiple upstream repositories, list them as indented bullets under `- Upstream:`. Keep package-specific sections such as `## Known Issues`, `## Architecture`, or licensing/maintainer notes in `README.md`.

Do not add a documentation link merely for completeness. Omit it when there is no meaningful user-facing documentation page for the package.

Do not add upstream links for inspiration or historical lineage. Omit them when the Hypervel package is maintained independently and is not expected to track upstream changes.

### Avoid overengineering

Build complete, long-term solutions, not MVPs or local workarounds. A broad change is correct when the root cause is in shared code, but every added mechanism must solve a real problem.

- **Do not add behavior to guard against unsupported API use.** Before adding defensive code, show that normal supported use actually behaves incorrectly and causes meaningful harm. Behavior that is only possible or surprising when an API is used outside its contract is not a bug.
- **Weigh machinery against real-world impact.** Rare-but-real failures with serious impact (such as corruption, leaks, or wrong results in supported workflows) must be fixed. Do not build complex machinery or add hot-path cost for rare, low-impact edge cases that do not earn it — prefer a simpler design or a clear fail-fast boundary, and raise the tradeoff with the owner if one remains.
- Prefer the simplest existing Hypervel API, PHP feature, or database constraint. Do not duplicate framework behavior with package-owned machinery.
- Do not add a new mechanism merely because it sounds robust, flexible, or potentially useful — for example, a registry, retry loop, configuration option, or extension point. It must solve a verified problem, meet a clear approved requirement, support a clearly likely need whose shape is understood even before its first use, or remove greater complexity elsewhere. Do not add generic flexibility for hypothetical consumers.
- Do not add machinery to preserve invariants across deliberate escape hatches such as `withoutEvents()`, raw builders, raw SQL, disabled middleware, or direct transport access unless the public contract explicitly promises that behavior.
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
- **Do not skip or remove tests except under the rules below.** Never comment out, skip, or avoid porting a test because the required functionality is missing. If Hypervel should support it, follow Framework bug fixes or Framework enhancements. If support is unclear, reach agreement with your peer first. For packages with a tracked upstream, keep every applicable upstream test, even if redundant. Consolidate duplicate Hypervel tests without losing distinct cases or stronger assertions. When a deliberate architectural or API difference requires adapting a test, preserve its original intent and coverage. Exclude a test only when the behavior it protects is intentionally unsupported or genuinely inapplicable to Hypervel. Remove tests for the approved unsupported features listed under [Porting Laravel Tests](docs/agents/porting.md#approved-unsupported-features) without asking. For any other exclusion or removal, reach consensus through a second-opinion loop on what the test covers and why removal is justified.
