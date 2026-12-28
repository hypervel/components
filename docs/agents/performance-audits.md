# Performance Engineering for Persistent Workers

For profiling, benchmarking and performance audits, start with [Performance](../../AGENTS.md#performance) and [Coroutine and Worker-Lifetime State](../../AGENTS.md#coroutine-and-worker-lifetime-state). Follow the repository’s approval rules. This guide grants no additional authority.

Choose the measure that describes the problem. A busy worker can improve even when the median time of one isolated call barely moves. Consider CPU, allocations, round trips, time holding scarce resources, pauses and memory under sustained load.

## Audit one workload from entry to cleanup

### 1. Find the cost

Start with a fresh profile of a representative workload. Pick the next area by total cost, frequency, growth with input size and cost under contention. Include workloads the current benchmark never exercises. An API returning JSON tells us little about authenticated web requests, job workers or broadcasting.

Trace through the public entry point, framework code, application hooks, dependencies, I/O and cleanup. Count how often each step runs per worker, request, query, row, attribute or listener. Separate CPU from waiting. Check whether a profiler attributed a resumed coroutine's work to the call that woke it. Confirm expensive steps with direct timing, query counts, allocation or pool measurements.

For each candidate write down the current cost, the smallest amount of work required, the inputs that can change the answer and the worst case for the proposed shortcut. If a work item exists, record this there. For an expensive redesign, measure an upper bound first. For example, compare normal Eloquent output with a hand-written equivalent using the same queries and response. If even that saves little, stop before building another reader.

### 2. Compare designs

Apply the [performance tradeoffs](../../AGENTS.md#performance) to the simplest correct alternative. Establish correct behavior independently if the baseline is wrong. Compare equivalent work. Estimate uses to break even from extra setup time divided by time saved per use. Count private copies caused by writes after forking.

Benchmark hot-path correctness fixes against credible alternatives. In `Container::resolve()`, a nested build can register an extender. Checking the existing resolution revision lets warmed builds skip looking up unrelated extenders. Test both an extender added during construction and the usual unchanged container. Reconsider the shortcut if keeping it correct costs more than it saves.

## Prove the result

### Correctness checks

Keep every applicable upstream test, including for redesigned components. Follow [Handling failing tests](../../AGENTS.md#handling-failing-tests) for adaptations and exclusions. Choose additional tests for the actual risks in the change. Reuse existing coverage when it would catch the regression.

- **Compare paths.** A subclass forwarding to its parent can force the general path. Use counting overrides to verify supported hooks. Check an independent expected result when both paths share code.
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

Look beyond the JSON benchmark. Exercise stateful pages and session updates, authorization across tenants, validation and data conversion, view rendering, queue workers, event dispatch, cache calls, rate limits, outbound clients, logging and message fan-out. Use the [framework audit list](https://github.com/hypervel/components/blob/next/docs/todo.md#performance-audit) to find gaps. A path missing from a profile may simply need its own workload.

Finish each coherent change before starting another. Check siblings and consumers, run the repository verification workflow, update affected documentation and benchmarks, and get the required independent code review. Keep unresolved decisions and the next action in any active plan. Reprofile after a batch so the next decision reflects the new costs.
