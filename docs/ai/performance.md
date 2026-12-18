# Performance Engineering for Persistent Workers

This playbook guides component design and performance work for persistent workers. It gives no separate authorization to implement a proposal or change repository instructions.

## Goal

Design the best framework for a persistent worker that serves many requests and jobs, several of which can be in progress at once. Keep it intuitive for Laravel developers, including where the best public API differs.

For each path ask **what would we build if we knew at startup that this application would run thousands of times?** Start from the work the caller needs done. Sketch what must happen for the next request on a warm worker. Explain why each remaining step depends on that request. Then compare the sketch with the actual call chain, including Hypervel's own shortcuts, context lookups and pool management.

Prepare stable decisions once. Supply live values when the operation runs. Give temporary state the shortest lifetime that lets its consumers share it. Aim to remove work from ordinary applications without requiring new annotations, special base classes, warmup commands or a different way to write application code.

Success includes lower CPU, fewer allocations and round trips, less time holding scarce resources, shorter pauses and predictable memory under sustained load. Choose the measure that describes the problem. A busy worker can improve even when the median time of one isolated call barely moves.

## When to diverge from Laravel

**Preserve Laravel public API parity by default. Design internals for persistent workers.** Start with the best design that keeps the public contract intact. If that design has a concrete drawback, apply the [compatibility rules in AGENTS.md](../../AGENTS.md#porting-packages) before proposing a departure.

- **Internals.** Start with the cleanest design for a persistent worker. Keep upstream structure where it helps future merges. Depart from it when repeating discovery, creating short-lived wrappers, rebuilding registrations or undoing process-wide mutations after each request makes the design slower, more complex or unsafe. A process-wide setting restored in `finally` can still be visible to another coroutine while the first is waiting.
- **Public behavior.** Check when registration closes, what is reused, which changes take effect immediately and what is guaranteed per call. Show where the existing behavior creates a concrete problem or disproportionate cost. For a performance claim, measure both designs.
- **Public APIs.** Show an ordinary call and the most affected real use before and after. Check named arguments, contracts, facades, subclasses, static types and package integrations. Weigh the benefit against the cost of adapting Laravel applications and packages.

Two existing choices illustrate different degrees of departure.

- Model authors can keep declaring casts through `casts()`. Hypervel can reuse those definitions across instances. Dynamic casts belong in `mergeCasts()` or `withCasts()`.
- The container changes the default lifetime and offers a distinct public method. For an ordinary unbound, worker-safe service, `$app->make(Formatter::class)` reuses the instance. A caller that needs to bypass the implicit lifetime for one resolution can use `$app->makeTransient(Formatter::class)`. Explicit lifetimes still apply. This keeps the common case cheap and makes the other intent visible at the call site.

## Decide where the work belongs

A single method often mixes several lifetimes. Split the decisions on paper first. A local variable or a change to an existing closure can be the entire implementation.

| Lifetime | What belongs here | What to check |
| --- | --- | --- |
| Application boot or registration | Route definitions, declared listeners, fixed options, middleware arguments | Who can still change the definition? Does preparing it here load optional code, run a constructor, throw earlier or open a resource? |
| Worker or loaded class | Stable method signatures, trait membership, conversion instructions, worker-safe services | Is the answer true for every instance, binding and application that can use it? Can the number of entries grow with traffic? |
| Physical connection or handle | Reusable transport resources and facts about that specific session | Which state expires on reconnect, reset, tenant switch, cancellation or release? |
| Request, job or other execution | Current user, locale, tenant, session, scoped services and logical leases | Where does this execution begin and end? Can a child outlive its parent? Can a long-running command process several jobs in one coroutine? |
| Batch or nested operation | Shared relation conversions, one set of query keys, a view render stack | Who starts and ends the outermost operation? Can a callback nest another operation or change a value during it? |
| Instance or individual call | Input values, mutable defaults, model visibility, query bindings, callback results | Which reads, writes, exceptions and side effects must happen for each item? |

Use these rules when choosing a lifetime.

1. **Choose when to prepare.** Parse a stable string where the closure is built. Prepare on first use when a class may never run or boot would trigger application code early. Compare startup time, first use, warm time and retained memory. Pre-fork PHP data can share memory until workers write to it. Count the private copies those writes cause.
2. **Reuse instructions independently of instances.** A worker can know how to supply a parameter while each request supplies a different user. Preserve container lifetimes, contextual bindings, callbacks and swaps. A cached closure can retain its bound object and everything reachable from it. Inspect captures, including implicit `$this`.
3. **Make invalidation the responsibility of the writer.** Identify every supported registration, replacement, purge and reset that changes the answer. Use the existing owner and its invalidation mechanism where possible. Prefer discarding a small derived table on an uncommon write over checking every setting on every read. Include cached misses. Test changes during the operation if callbacks can affect that same operation.
4. **Bound the retained data.** State the key set and what each value retains. Count combinations and variants, including failed lookups. Loaded classes and registered routes can give a natural bound. Raw URLs, runtime event names, tenant IDs, arbitrary SQL and user input do not. Prefer a smaller stable key, a shorter lifetime or recomputation. Only evict entries that are safe to recreate. Include `flushState()` for static caches and register cleanup where needed. Check container replacement.
5. **Keep mutable state with its owner.** Pass a local value through internal calls when possible. Use `CoroutineContext` or a scoped binding for shared execution state. Group fields read together when that saves repeated lookups or array copies. For copied child contexts decide explicitly what is shared, replicated via `ReplicableContext` or excluded via `NonCopyableContext`. A worker-wide flag cannot tell which request is active.
6. **Define ownership outside coroutines.** Trace CLI commands, synchronous tests and tasks that enter and leave a coroutine. Define who replaces and releases state when there is no coroutine teardown. Keep lookups consistent with ownership through failed replacement and callbacks that install a new owner under the same name.
7. **Check first use under concurrency.** If preparing a shared value can yield or re-enter the same code, trace what a second caller observes. Publish complete state. Determine who owns a failed or canceled build and what waiters receive. Coordinate only where overlap is reachable and harmful.
8. **Design the end of the operation too.** Trace return, exception, cancellation and nested cleanup. Release only what the operation still owns. Preserve transactions, pins and cancellation semantics. Return idle resources before unrelated long waits where safe. Return a borrowed connection once the operation no longer needs it. A callback or object wakeup hook may need the same pool. Test with a pool of one. Test the next borrower or job.

**Fork boundaries matter.** Keep live client sockets, PDO, Redis and cURL handles, coroutine channels and closures capturing them out of inherited worker state. Create them in the owning process or release them before the fork, as the database and HTTP providers do in `BeforeServerFork`. For deliberately shared `Swoole\Table` storage, create tables in `BeforeServerStart`, seal named table managers there and destroy tables only in the creating process.

## Audit one workload from entry to cleanup

### 1. Find the cost

Start with a fresh profile of a representative workload. Pick the next area by total cost, frequency, growth with input size and cost under contention. Include workloads the current benchmark never exercises. An API returning JSON tells us little about authenticated web requests, job workers or broadcasting.

Trace through the public entry point, framework code, application hooks, dependencies, I/O and cleanup. Count how often each step runs per worker, request, query, row, attribute or listener. Separate CPU from waiting. Check whether a profiler attributed a resumed coroutine's work to the call that woke it. Confirm expensive steps with direct timing, query counts, allocation or pool measurements.

For each candidate write down the current cost, the smallest amount of work required, the inputs that can change the answer and the worst case for the proposed shortcut. If a work item exists, record this there. For an expensive redesign, measure an upper bound first. For example, compare normal Eloquent output with a hand-written equivalent using the same queries and response. If even that saves little, stop before building another reader.

### 2. Look for a simpler design

Choose the questions that apply to the measured cost.

- **Can the step disappear?** Skip an empty pipeline, avoid creating an event nobody can receive, remove an intermediate collection, avoid converting a row to an object only to cast it back. Verify what the skipped layer does for callbacks, exception handling and cleanup.
- **Can the producer supply the right representation?** Normalize options when accepting a definition. Build the lookup table in the form the reader uses. Pass an already resolved value down the existing call chain. Avoid repeated parsing, string assembly, hashing, array merging and copying.
- **Can we update data in place?** Copying a growing PHP array on each write can make a loop quadratic. Update it where it lives. Avoid holding an `&` reference to an element across callbacks that copy the array. The copy shares that element.
- **Can we decide once how to execute?** Move stable choices out of loops and inner closures. Go beyond caching reflection objects when every call still interprets the same metadata. Compare a few prepared values with a small per-class plan. Keep the dynamic part explicit.
- **Can we share work across a batch?** Gather keys while traversing rows, deduplicate once, group compatible queries, share results within one conversion. Check order, identity, duplicates, empty inputs, partial failures and how much memory a large batch needs. Preserve streaming where callers depend on it.
- **Can we reduce waits?** Count database, Redis and network calls. Try doing less, combining operations or using a suitable native primitive before adding concurrency. For parallel I/O, trace session ownership, pool capacity, parent and child context, callback order, atomicity, errors and cancellation. Test throughput under contention as well as single-request latency.
- **Can we remove work at teardown?** Look for reference cycles, closures retaining requests, repeated full-context scans, pool resets and deferred callbacks. Check what a worker still holds while blocked. Release the last job or message batch before waiting for the next one. Measure what survives after many operations and how long the worker pauses.
- **Can a previous optimization now go away?** Recheck old descriptors, guards, indexes and duplicated paths after changing the layer underneath. Remove redundant machinery when the simpler path wins.

Prefer one implementation. If specialization still pays, put the choice at the outermost point where it is valid. Share the parts that establish behavior, especially callbacks, ordering, error handling and cleanup. Keep the general path usable for supported cases the shortcut cannot serve. Measure the cost paid by everyone who misses. If a shortcut stops applying partway through, resume from the work already done. Restarting can repeat queries or run callbacks twice.

### 3. Decide what is worth trading

| Proposed cost | Decision rule |
| --- | --- |
| A small local change with no new state, path or API | Keep any repeatable gain on real input. Nanoseconds matter in a frequently repeated operation. |
| More boot work, first-use cost or worker memory | Show where the cost is recovered. Estimate uses to break even from extra setup time divided by time saved per use. Count memory across workers and check short-lived commands and infrequent paths. |
| A cache, a second path or a slower fallback | Show a repeatable benefit on a frequent or growing path. Include key construction, lookup, rebuild and rejection costs. Compare with the best simpler implementation. Explain how the paths stay in sync. |
| Less dynamic configuration or a stable class declaration | Identify the actual dynamic use, evidence of its frequency and the supported way to express it instead. A declaration that can be reused need not be invoked exactly once. Document what callers can rely on. |
| Narrowing a protected extension point | Preserve useful hooks. For an obscure hook, compare the whole design with and without it. Show whether duplicate logic, reflection lists, invalidation or fallback regressions make support disproportionately costly. Measure any speed claim. |
| A new public API or a different result contract | Show why the best compatible alternative falls short. Include migration, typing, documentation, testing and long-term maintenance. If speed is the sole reason for a new API, require a substantial measured gain that an internal change cannot deliver. |

Hypervel 0.4 is greenfield. Compatibility with earlier Hypervel versions carries no weight here. The cost of adapting real Laravel applications and packages does. Check upstream usage and real consumers before retiring a hook. Consider whether preserving the hook justifies the added complexity and performance cost. Propose worthwhile improvements to the owner even when they require dropping compatibility. Show which supported customizations would change and document the replacement. Use `final` to make an old override fail at class load. A private helper alone allows a subclass to declare a same-named method. Never silently skip a supported override.

Seek peer agreement on a proposed Laravel departure before committing to a design. Obtain owner approval before changing a public contract, removing a capability or accepting a meaningful regression, subject to any explicit authorization for that work. Present the affected code, numbers, alternatives, replacement and recommendation together. A specific batch's authority stays with that batch.

**Keep correctness, isolation and safety intact.** Never trade away tenant boundaries, authorization, data integrity, atomicity, cancellation handling, bounded worker memory or correct resource ownership. A faster result due to missing work is a failed experiment. If a baseline is wrong, establish correct behavior independently and compare equivalent work.

### 4. Challenge the design

Before building, get an independent second opinion on the measured problem, proposed design, new retained state and alternatives as required by repository rules and any active plan. Ask what could be deleted and what would go wrong for an ordinary caller. Apply the same standard to review bots, peers and your own ideas.

- Demonstrate a supported way to reach the proposed failure and describe the harm. Trace callers, tests, history and upstream intent. A reproducer establishes behavior. Establish the contract separately. Rare, supported failures count.
- Reject speculative guards, compatibility shims, universal compilers, blanket freezes, configuration switches and new registries without a concrete need. A sequence of special cases is a reason to revisit the ownership boundary.
- Keep dynamic application code where it belongs. A declaration being stable does not make its callback result stable. A known class name does not establish the lifetime of its instance.
- If callers start duplicating checks, centralize the decision with the state owner. For example, streams and Redis know when they may wait. The database resolver tracks leases in `ConnectionLeaseState`. Each lease decides whether it can release its session.
- Benchmark hot-path correctness fixes against credible alternatives. In `Container::resolve()`, a nested build can register an extender. Checking the existing resolution revision lets warmed builds skip looking up unrelated extenders. Test both an extender added during construction and the usual unchanged container. Reconsider the shortcut if keeping it correct costs more than it saves.

## Prove the result

### Correctness checks

Keep every applicable upstream test, including for redesigned components. Follow [Handling failing tests](../../AGENTS.md#handling-failing-tests) for adaptations and exclusions. Choose additional tests for the actual risks in the change. Reuse existing coverage when it would catch the regression.

- **Compare paths.** Exercise the public API with the same input on the optimized and general paths. A subclass forwarding to its parent can force the general path. Check values, types, keys, ordering, exceptions, callback sequence and visible side effects. For skipped extension points, use counting overrides to prove each one still runs when supplied. Verify an independent expected result if both paths share the code under test.
- **Vary the order and the inputs.** Run cold, warm, changed, then back to the original. Include real model traits such as `HasUuids` and `HasUlids`, a first construction with attributes and a warmed service whose dependency registers an extender mid-build. Check that ordinary cases actually use the intended optimization. Cover a cached miss followed by registration. Alternate users, tenants and connections where relevant.
- **Force overlap.** Interleave two coroutines on the same worker at a real suspension point. Assert each sees its own state during and after the overlap. Check a child with copied context, nested calls, repeated jobs and non-coroutine entry points where supported.
- **Prove cleanup.** Test an exception or cancellation at the relevant boundary, including throwing cleanup where it can happen. Verify ownership, capacity and the next use. For retention risks use weak references, bounded entry counts or repeated operations with distinct keys. A passing test in a fresh process cannot establish isolation across requests.

### Measure what persistence changes

Follow the relevant benchmark README and any active plan for baselines, run counts, thresholds, targeted tracing checks and batch comparisons. Confirm the machine is idle with the owner before benchmarking unless the owner has explicitly given standing confirmation for this work.

- Compare first use and warm use, single and alternating classes, small and large inputs, hits and misses. Time the caller as well as the operation. Verify the same work is done on both sides. A micro gain can be real even when application throughput is within noise.
- Time code that runs between I/O waits around real I/O, not only in a tight loop. A Redis pool checkout took 2.4 µs in a tight loop and added 8 µs between real commands, with the same system calls. Compare the operation with and without the step.
- For retained state, exercise a working set to saturation, then vary inputs. Distinguish peak heap per operation from retained heap, process memory, live references and collector pauses between operations. Repeat with a populated worker. A stable warmup has a plateau.
- Use a real server and services for overlapping requests, sockets or pool contention. Check throughput at capacity, CPU per operation, tail latency at a fixed load, errors and pool waits where relevant. For streams, measure time to first event and gaps between events alongside total duration and throughput. Repeat after failures. Use a job or message workload when HTTP would miss the change.
- Remeasure affected paths on the final code. Report regressions and uncertainty alongside improvements. Revert failed experiments and record the reason. Never add percentages from separate comparisons.

### Examples that set the standard

These are individual comparisons from the framework's benchmark records. Use them to calibrate decisions, never as targets for another workload. The [performance investigation](../plans/2026-12-11-0422-hypervel-performance-optimizations.md) covers more examples, rejected designs and measurement pitfalls.

| Evidence | Lesson |
| --- | --- |
| [Eloquent serialization changes](../../tests/Benchmarks/Eloquent/results.md#serialization-plan) reduced time for 100 plain models from 271 to 133 µs. For a subclass on the general path the medians were 372 and 386 µs, with overlapping ranges. | Show the cost and uncertainty on the fallback. Separate stable class facts from a collection's temporary work and each model's current settings. |
| [Container lookups](../../tests/Benchmarks/Container/results.md) took a warm singleton from 203 to 41 ns. A lookup the map could not serve paid about 25 ns. The request benchmark could not separate the gain from noise. | A clear gain on a common operation can stand on its own. Count calls before claiming an application speedup. |
| [Database leases](../../tests/Benchmarks/Database/results.md) eliminated five collector runs per 10,000 requests in the experiment. With 100,000 held objects the collector had taken 93 ms in total. | Removing a cycle can protect every coroutine sharing the worker. Test a populated worker even if an empty one shows little difference. |
| [Validation](../../tests/Benchmarks/Validation/results.md) reduced a structured validation case from 100 queries to one. Several incorrect baseline cases were excluded from speed comparisons. | Look for repeated I/O before optimizing the PHP around it. Verify equivalent results before quoting speedups. |

Two rejected approaches are equally instructive. The [Eloquent benchmark](../../tests/Benchmarks/Eloquent/results.md#pass-handed-to-the-relation-step) compares a worker-wide shortcut for the last serialization pass with passing the active pass down. The shortcut made a lookup slower when another coroutine had begun a pass more recently. Passing the value down won on whole conversions and needed no additional state. In the [container comparison](../../tests/Benchmarks/Container/results.md#checked-and-dropped), a second copy of resolution logic saved another 40–70 ns on some builds at the cost of duplicating cycle checks, stack handling and cleanup. The shared implementation won on maintainability.

## Architectural questions for a framework audit

Use these comparisons when a workload points to the area. They illustrate how far to question the design. If there is an active plan, track investigations there.

| Area | Designs worth comparing | What settles the choice |
| --- | --- | --- |
| Registrations and config | A definition fixed at boot with scoped runtime values, versus a mutable registry with invalidation on writes | Show which checks disappear and which updates real apps need. A blanket container freeze was already rejected because it added a second mode. |
| Models, builders and container | One path with explicit customization points, versus per-class detection of overrides and a fallback | Try a real customization such as model date serialization. Count the branches and lists removed, measure ordinary and customized calls, and show how to port the override. |
| HTTP | A Swoole-backed request and response API, versus preparing HttpFoundation data lazily | Compare end-to-end requests, including a middleware-heavy route and streaming. Account for header handling, files, exceptions and packages that type-hint Symfony classes. |
| Execution state | Group related fields by owner, versus separate context keys or one shared execution object | Count context accesses and copies. Check child isolation, tests that carry selected values across requests and non-coroutine cleanup. Avoid forcing independent subsystems to share a lifetime. |
| ORM results | Explicit array projections versus model hydration | Compare the same output, scopes, casts, visibility, relation matching and pagination. Check what happens when a model gains an accessor. |
| Database concurrency | Overlap independent reads or run them serially | Compare session guarantees, callback order, pool pressure and tail latency for a single request and under load. |

Look beyond the JSON benchmark. Exercise stateful pages and session updates, authorization across tenants, validation and data conversion, view rendering, queue workers, event dispatch, cache calls, rate limits, outbound clients, logging and message fan-out. Use the [framework audit list](../todo.md#performance-audit) to find gaps. A path missing from a profile may simply need its own workload.

Finish each coherent change before starting another. Check siblings and consumers, run the repository verification workflow, update affected documentation and benchmarks, and get the required independent code review. Keep unresolved decisions and the next action in any active plan. Reprofile after a batch so the next decision reflects the new costs.
