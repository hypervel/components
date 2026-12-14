# Qualify Native Function Calls

## Status

Implemented on branch `improve/php-cs-native-functions`, using `use function` imports
instead of leading backslashes (see Implementation notes). The baseline is
`843ca6dd0` on `0.4`. Every measurement below used an export of that commit in a scratch
directory.

### Implementation notes

The implementation differs from the design below in these points:

- **Scan scope.** `sync.php` loads the Finder from `.php-cs-fixer.php`, so it scans every
  file the fixer rewrites: `src`, `tests`, `types`, `dogfood`, `bin` and `phpstan-stubs`.
- **Scan method.** Both scans read PHP tokens. In test files, the content of each string
  literal that contains `namespace` is tokenized and scanned the same way. There is no
  regex, so methods without modifiers are never reported.
- **Scan rules.** A named function declared inside a method body counts as a declaration,
  because PHP declares it in the namespace when the method runs. An anonymous class body is
  recognized only after its constructor arguments close, so a closure argument does not turn
  the class's methods into functions. Over the 11,983 files in the fixer's scope, the token
  scan finds the same declarations as a php-parser `Function_` traversal.
- **Bypass check.** The fixer never removes an import or a leading backslash, so adding an
  exclusion does not undo an existing one. The sync and `--check` therefore fail on each
  `use function` import or fully qualified call of an excluded name in the namespace that
  declares the replacement. Calls in the file that declares the replacement are allowed,
  because they delegate to the native function, as the SSH and Queue fixtures do with
  `\unlink()` and `\pcntl_exec()`. A repository-wide ban is not possible: `src/phpstan`
  imports excluded names such as `file_get_contents` in namespaces without a replacement.
  The current tree has no bypass.
- **An 18th name was found.** `tests/PHPStan/Fixtures/Macros/namespaced-macros.php` declares
  `strlen()` in its own namespace on purpose. `tests/PHPStan/Type/data/macros-probe.php`
  asserts that a macro closure resolves to that function. Excluding `strlen` everywhere
  would cost throughput, so the fixture is excluded from the fixer with `notPath()` instead.
  The scanner's own test fixtures in `tests/Foundation/Console/Fixtures/NativeFunctions/`
  are excluded the same way.
- **Imports instead of backslashes.** `global_namespace_import` sets `import_functions` to
  `true`, so the fixer turns each qualified native call into a `use function` import and
  leaves the call site as `strlen($value)`. An imported function compiles to the same
  opcodes as a qualified call (`STRLEN`, `FRAMELESS_ICALL_2`, `INIT_FCALL` + `DO_ICALL`),
  and it bypasses a namespaced replacement in the same way, so the exclusion list applies
  unchanged. Call sites stay identical to upstream Laravel code, and the rewrite touches
  import blocks instead of method bodies: 27,084 inserted and 255 deleted lines, against
  43,753 and 44,863 for the backslash form.
  - The existing `use function` imports of global functions are kept.
  - Files without a namespace are left unchanged, because `scope` is `namespaced`. Calls in
    the global namespace already resolve at compile time, so qualifying them gains nothing.
    With `scope => 'all'`, the fixer qualified the configs in `src/foundation/config/` but
    not their generated copies in the skeletons, and `composer check:skeleton-config`
    failed. The 142 files without a namespace now match the baseline.
  - 45 namespaced files keep 229 qualified calls. Each of these files also uses the same
    function as a first-class callable, such as `is_string(...)`. The fixer does not
    qualify first-class callables and does not import a name that is still referenced
    unqualified. Both forms compile the same way.
  - A php-parser comparison of both rewrites resolved all 67,486 function calls in 5,473
    files to the same names. The same comparison between the original code and the
    backslash rewrite reported 5,078 files, which confirms that it detects differences.
  - Imports of namespaced functions, such as `use function Aws\serialize;`, are kept, and
    their calls stay unimported. No import aliases a native name.
- **Function list.** `functions.php` has 1,799 names: the union of PHP 8.4.28 and 8.5.13
  images built from `.github/docker/ci/Dockerfile` with its PHP extension steps (Swoole
  nightly, 6.3.1-dev). `--check --runtime` passes in both images.
- **Runtime check is manual.** CI runs `--check` only. A native function missing from the
  list stays unqualified, which is correct and only slower, so failing every pull request
  when a nightly image gains a function costs more than it protects. `--check --runtime`
  is a manual step for PHP and extension upgrades, documented in
  `bin/native-functions/README.md`.
- **Release notes.** Not added. `src/docs/releases.md` is a release overview rather than a
  change log.

The plan enables php-cs-fixer's `native_function_invocation` rule for every native PHP
function, using a function list pinned in the repository instead of the fixer's
environment-dependent `@internal` set. Seventeen names are excluded:

- 16 native functions that tests replace through PHP's namespace fallback.
- `log`, which `Hypervel\Log\log()` also uses.

A checker in `bin/native-functions/` generates the exclusion list from the code and fails CI
when the list is out of date. No source file or test changes behavior.

| Item | Result |
|---|---|
| HTTP throughput gain (OPcache, single worker, wrk) | +5.8% to +9.0% across seven scenarios, the same as unrestricted `@internal` within noise |
| Call sites qualified | 28,029 in `src`; unrestricted `@internal` qualifies 28,355 |
| Tests broken by the rule applied to `src` and `tests` | None in the four directories unrestricted `@internal` breaks (22 tests there). Other directories were not rerun (see Verification) |
| Production code broken by the rule | None; the fixer's `@all` set breaks production code |
| Source or test changes needed | None |
| Files rewritten by the fixer | 5,091: 2,720 in `src`, 2,359 in `tests`, 9 in `dogfood`, 2 in `types`, 1 in `bin` |

## Why Qualified Calls Are Faster

Inside a namespace, PHP resolves an unqualified call such as `strlen($value)` at runtime.
It first looks for `Current\Namespace\strlen()` and falls back to the global function. A
fully qualified call such as `\strlen($value)` is resolved when the file is compiled.

Compiled opcodes for the same function body, with OPcache's optimizer output:

```text
strlen($s)     INIT_NS_FCALL_BY_NAME "App\strlen", SEND_VAR_EX, DO_FCALL
\strlen($s)    STRLEN
\flock($h, …)  INIT_FCALL "flock", SEND_VAR, …, DO_ICALL
```

There are two separate gains:

- About 45 functions are compiled into dedicated opcodes or evaluated at compile time when
  they are qualified: `strlen`, `count`, `is_*`, `in_array`, `array_key_exists`, `defined`,
  `function_exists`, `sprintf` and others. This is the fixer's `@compiler_optimized` set.
- Every other qualified native function is bound with `INIT_FCALL` at compile time, which
  skips the namespace lookup and the runtime-cache check on every call.

## Measurements

### Throughput

The measurements used PHP 8.4.27 NTS, Swoole 6.3.0 and macOS with CLI OPcache on and JIT
off. Each variant ran in a real 0.4 skeleton application on one Swoole worker
(`SERVER_MAX_REQUESTS=0`, array cache and session). wrk ran with 2 threads and 64
connections for 6 seconds per sample. Variants were interleaved, their order alternated each
round, and the table reports the median of five rounds.

"Pinned + exclusions" is the configuration this plan proposes: `@internal` minus the 17
excluded names.

| Scenario | Baseline rps | `@internal` | Pinned + exclusions |
|---|---:|---:|---:|
| `bare` | 17,499 | +8.7% | +8.0% |
| `api_hello` | 15,127 | +8.5% | +9.0% |
| `api_user` | 9,943 | +7.6% | +7.5% |
| `api_echo` | 9,001 | +8.4% | +8.1% |
| `api_form` | 5,243 | +7.5% | +7.2% |
| `web_hello` | 5,498 | +6.7% | +5.8% |
| `welcome` | 4,588 | +6.4% | +6.5% |

The `welcome` row comes from a seven-round rerun with the two variants' ports swapped. The
first run measured `welcome` at −9.9% for the variant on port 9613. An earlier run had also
shown −9.4% for whichever variant was on port 9613. Both values disappeared once the
variant moved to another port or the run was repeated. The likely cause is the third server
process rather than the code, but this has not been confirmed. Nothing else in either run
regressed.

Earlier runs measured the smaller sets against the same baseline:

- `@compiler_optimized`: +1.3% to +5.2%.
- `@all`: +4.4% to +7.2%.

Gains of a few percent move by one to three points between runs on this machine, so read
the tables as ranges.

### Linux

On Linux arm64 (Swoole nightly container, OPcache on), the measurement ran the in-process
lifecycle (`RequestBridge` → `Kernel::handle()` → `terminate()`). It covered six rounds in
alternating order.

| Scenario | Baseline | `@compiler_optimized` | `@all` |
|---|---:|---:|---:|
| `bare` (median) | 24.73 µs | −4.4% | −4.8% |
| `api_hello` (minimum) | 28.18 µs | −4.0% | −4.3% |
| `api_user` (median) | 48.98 µs | −5.8% | −6.9% |

`@internal` has not been measured on Linux yet. The verification section includes it.

### Cost of the exclusions

The exclusions leave 326 call sites unqualified across the whole framework. The fixer's
`exclude` option works by function name, so excluding `fopen` for the SSH tests also leaves
every other `fopen()` call in `src` unqualified.

| Function | Unqualified calls in `src` |
|---|---:|
| `file_get_contents` | 82 |
| `fclose` | 63 |
| `unlink` | 37 |
| `fopen` | 27 |
| `rename` | 18 |
| `posix_kill` | 17 |
| `hash_file` | 14 |
| `flock`, `tempnam`, `chmod`, `fileperms` | 13 each |
| `mkdir` | 11 |
| `scandir` | 8 |
| `rmdir` | 7 |
| `pcntl_exec`, `stream_wrapper_register` | 2 each |

The cost is negligible for three reasons:

- None of these functions is in `@compiler_optimized`, so qualifying them would not produce
  a dedicated opcode.
- An unqualified call stores its resolved function in the runtime cache after the first
  call, so later calls only pay a few nanoseconds more. Each of these functions makes a
  system call that takes microseconds.
- In the HTTP packages, they appear only on conditional paths: file responses
  (`ResponseBridge`), uploaded files and Blade compilation. None of the benchmark scenarios
  runs them on every request.

The throughput table confirms this: pinned + exclusions and unrestricted `@internal` differ
only within noise.

## Choosing the Fixer Scope

### `@all` is not usable

The fixer's `@all` set qualifies every unqualified function call. It does not check whether
a global function with that name exists (`getFunctionFilter()` returns `true` for every
name). Hypervel calls its own namespaced functions without a leading backslash from
inside the same namespace, so `@all` turns those calls into calls to functions that do
not exist.

Examples from `src`:

| Function | Defined in | Called from |
|---|---|---|
| `seconds()`, `minutes()`, `microseconds()` | `Hypervel\Support` | `support/src/Sleep.php` |
| `enum_value()` | `Hypervel\Support` | `collections/src/Collection.php`, `LazyCollection.php`, `support/src/Js.php`, `Manager.php` |
| `enum_from()`, `parse_boolean()` | `Hypervel\Support` | `support/src/DataObject.php`, `collections/src/LazyCollection.php` |
| `package_path()`, `testbench_path()`, `join_paths()`, `is_testbench_cli()` | `Hypervel\Testbench` | `testbench/src/Bootstrapper.php` |

In total, 14 namespaced functions break, called from 75 files. These are fatal errors in
production code, not only in tests. Under `@all`, about 66 of the 70 test directories
fail, with about 30,000 errors. `package_path()` alone accounts for 30,470 of them, because
almost every test case boots through Testbench. A ParaTest run of the whole suite aborts
when a `QueueWorkerTest` worker crashes.

### `@internal` is environment-dependent

`@internal` reads `get_defined_functions()['internal']` from the PHP process that runs the
fixer. That list changes with the loaded extensions:

| Environment | Internal functions | Only in this environment and called in `src` |
|---|---:|---|
| macOS, Homebrew PHP 8.4.27 | 2,221 | `_`, `imagecreatetruecolor` |
| Linux, `phpswoole/swoole:php8.4` + `pcntl intl gmp bcmath` | 1,681 | `ssh2_auth_agent`, `ssh2_auth_password`, `ssh2_auth_pubkey`, `ssh2_connect`, `ssh2_disconnect`, `ssh2_fingerprint`, `ssh2_hostkey`, `ssh2_send_eof`, `ssh2_shell_resize` |

With plain `@internal`, a contributor on macOS and the CI lint job produce different
rewrites. The CI image `ghcr.io/hypervel/components-ci` is private, so contributors cannot
reproduce the CI result locally. The plan therefore pins the function list in the repository.

An explicit `include` list does not depend on the fixer's environment. A scratch run on
macOS, where `ssh2` is not loaded, still qualified `ssh2_connect()` because the name was in
`include`. The same run confirmed that `exclude` takes precedence over `include`.

### `@compiler_optimized` alone

The `@compiler_optimized` set breaks no tests, because none of the intercepted functions is
in that set. It recovers roughly half of the gain. That safety is a coincidence of today's
tests and not a property of the set. A future test that intercepts `function_exists()` or
`extension_loaded()` would break the same way. The exclusion checker in this plan covers
that case for every set, so `@compiler_optimized` gains nothing in safety.

## Tests That Intercept Native Functions

With unrestricted `@internal`, 22 tests fail. The fixer was applied first to `src` only,
then to both `src` and `tests`. Both runs produced the same 22 new failures, and every
other directory matched the baseline.

| Directory | Tests | Intercepted function | Interception |
|---|---|---|---|
| Cache | `CacheFileStoreTest::testLockOperationsRejectAFileReplacedAfterOpening` (2 data sets) | `Hypervel\Filesystem\flock` | `tests/Cache/Fixtures/replaced_lock_file.php`, child process |
| Filesystem | `LeasedStreamTest::testRegistrationFailureClosesResourceAndFinalizesLeaseTransactionally` | `Hypervel\Filesystem\stream_wrapper_register` | Code string passed to `php -r` |
| Filesystem | `LeasedStreamTest::testOpenFailureClosesResourceAndFinalizesLeaseTransactionally` | `Hypervel\Filesystem\fopen` | Code string passed to `php -r` |
| Queue | `WorkerTimeoutTest::testContainerWorkerExitsWithItsTimeoutStatus` (2 data sets) | `Hypervel\Queue\posix_kill`, `pcntl_exec` | `tests/Queue/Fixtures/container-worker.php`, child process |
| SSH | 16 tests in `ConnectionTest`, `Transfer/TransferTest`, `Rsync/RsyncTest`, `Sftp/FakeSftpTest`, `Console/BenchmarkCommandTest`, `Console/SoakCommandTest`, `Console/InteractsWithSshTargetsTest`, `Console/WorkloadPayloadTest` | 12 functions across six `Hypervel\Ssh\*` namespaces | `tests/Ssh/Fixtures/FilesystemFunctions.php` |

All of them replace a native function by defining a function with the same name in the
source namespace. A qualified call skips that namespace lookup, so the replacement never
runs. Excluding the 16 names lets every one of these tests pass unchanged. The scratch run
used the exclusion list on both `src` and `tests`. Cache, Filesystem, Queue and SSH matched
the baseline exactly, including assertion counts.

Excluding the names is chosen over changing the tests. None of the tests can be fixed by
changing the test alone, and each fix needs a production seam:

- The Cache fixture has to act between opening the lock file and taking `LOCK_EX`.
  `FileStore` constructs `LockableFile` internally.
- The Queue test exercises `Worker::terminateProcess()` itself. The existing
  `Worker::killUsing()` callback runs before termination and cannot replace it.
- `LeasedStream::stream_open()` returns `false` only for an invalid context. `wrap()`
  always builds a valid one. `register()` checks `stream_get_wrappers()` before calling
  `stream_wrapper_register()`, so pre-registering the protocol takes a different branch.
  Neither failure can be produced from outside the class.
- The SSH tests inject failures deep inside objects that `Connection`, `PendingConnection`,
  `SshFake` and the console commands construct with `new`.

Those seams would change four packages:

- Optional constructor parameters on 11 SSH classes.
- Two protected methods on the Laravel-ported `LockableFile` and `FileStore`.
- Either hooks on `LeasedStream` or the removal of two tests.

None of this would improve throughput measurably. The seams remain available as optional
follow-up work (see "Follow-up: Removing Exclusions").

## Design

### Principles

- No source or test behavior changes. The repository changes are:
  - the fixer rule and the two generated lists;
  - the checker and its CI wiring;
  - documentation;
  - the mechanical rewrite.
- Exclusions are derived from the code. Each entry records the files that require it, and CI
  fails when the list does not match the code. Nobody edits the list by hand.
- The function list is pinned, so every environment produces the same rewrite.
- The fixer only adds backslashes and never removes them.

### 1. Fixer configuration

```php
'native_function_invocation' => [
    'include' => require __DIR__ . '/bin/native-functions/functions.php',
    'exclude' => require __DIR__ . '/bin/native-functions/excluded.php',
    'scope' => 'all',
    'strict' => false,
],
```

- `include` is the pinned function list (section 2).
- `exclude` is the generated exclusion list (section 2). Exclusion works by name and
  applies to every file the Finder covers, including `tests/`.
- `strict => false` keeps existing qualified calls, including calls to a global userland
  function or to a native function outside the list. The scratch run with `strict => true`
  removed no backslash in `src`, so the setting only matters for future code.
- A hand-written `\fopen()` in a package whose tests replace `fopen` still skips the
  replacement. That test then fails, so the mistake is visible. Section 4 adds a
  convention against it.
- The Finder scope stays as it is. Update `->notPath('#^bin/(?!sync-skeleton-config/)#')`
  so the new `bin/native-functions/` directory is also checked.

### 2. Lists and checker: `bin/native-functions/`

Follow the `bin/sync-skeleton-config/` pattern: a `Hypervel\Tools` class in `sync.php`, a
`--check` flag and a short `README.md`.

| File | Content | Produced by |
|---|---|---|
| `functions.php` | Sorted `return [...]` of native function names | `sync.php --functions`, run in each supported CI image |
| `excluded.php` | Sorted `return [...]` of excluded names, each with a comment naming the files that require it | `sync.php`, in any environment |
| `sync.php` | Generator and checker | — |
| `README.md` | When and how to regenerate the lists | — |

Expected `excluded.php` today (abbreviated):

```php
<?php

declare(strict_types=1);

// Generated by bin/native-functions/sync.php. Do not edit.
return [
    'chmod', // tests/Ssh/Fixtures/FilesystemFunctions.php
    'fclose', // tests/Ssh/Fixtures/FilesystemFunctions.php
    'flock', // tests/Cache/Fixtures/replaced_lock_file.php
    'fopen', // tests/Filesystem/LeasedStreamTest.php, tests/Ssh/Fixtures/FilesystemFunctions.php
    'log', // src/log/src/functions.php
    'pcntl_exec', // tests/Queue/Fixtures/container-worker.php
    // ...
];
```

**Function list.** `sync.php --functions` reads `get_defined_functions()['internal']`,
merges the names into the existing list and writes the sorted result. Run it in the
PHP 8.4 and 8.5 CI images. The union of runtimes is safe:

- A qualified call to a function that is not loaded fails the same way the unqualified call
  would, because both resolve to the missing global function.
- A global polyfill is still found by a qualified call.
- If a namespaced function shares the name, the exclusion scan finds it.

**Exclusion scan.** `sync.php` excludes a name from `functions.php` when either of the
following applies:

1. A function with that name is declared in a namespace in a file under `src/`. The scan
   reads PHP tokens, so it sees only real code. It ignores methods and `use function`
   imports. Today this finds `log`, from `Hypervel\Log\log()`.
2. A function with that name is declared in a file under `tests/`, in a `Hypervel\`
   namespace outside `Hypervel\Tests\`. The scan is textual, so it also finds code strings
   that tests pass to child processes, as `LeasedStreamTest` does. Today this finds 16
   names.

The textual scan ignores declarations that start with `public`, `protected`, `private`,
`static`, `abstract` or `final`. A method without a modifier that has a native name would
be reported as a false positive. The cost is one unnecessary exclusion, not a broken
rewrite.

A prototype of both scans ran in 1.6 seconds over the current `src` and `tests`. It found
exactly the 17 names in the Status section, including the two `LeasedStreamTest` overrides
defined inside strings.

**`--check`** fails when:

1. `excluded.php` differs from the scan. A missing name means a new replacement would stop
   working. A stale name means a replacement was removed but its function stays
   unqualified. Failing on stale names returns the gain as soon as an interception is
   removed.
2. `functions.php` is not sorted and unique.

**`--check --runtime`** also fails when the current runtime has an internal function that
is missing from `functions.php`. Run it manually in each CI image when PHP or an extension
is upgraded. CI does not run it: a missing function stays unqualified, which is correct and
only slower, and a nightly image that gains a function would otherwise fail unrelated pull
requests.

### 3. Composer scripts and CI

- Add `"sync:native-functions": "@php bin/native-functions/sync.php"` and
  `"check:native-functions": "@php bin/native-functions/sync.php --check"`.
- Add `@check:native-functions` to `check`.
- Add `@sync:native-functions` as the first step of `fix`, because the exclusion list
  changes what `lint:fix` writes.
- Lint job in `.github/workflows/tests.yml`: run
  `php bin/native-functions/sync.php --check` before "Check code style". A stale
  exclusion list also makes the fixer report a diff, and running the checker first gives
  the clearer error.
- Add a `tests/Foundation/Console/SyncNativeFunctionsTest.php` next to
  `SyncSkeletonConfigTest.php`. It should cover a missing name, a stale name, an override
  inside a string, and an ignored method or `use function` import.

### 4. Documentation

- `AGENTS.md`, "Code conventions": native function calls are qualified by php-cs-fixer
  from `bin/native-functions/functions.php`. Do not add or remove the backslashes by hand.
  Never write `\name()` for a function listed in `excluded.php`, because that skips the
  test replacement that requires the exclusion.
- `AGENTS.md`, "Writing Tests": a test may replace a native function by declaring it in a
  source namespace only together with `composer sync:native-functions`. That command
  excludes the name everywhere in the framework. Prefer an injection point when the code
  already has one. Do not add an exclusion for a `@compiler_optimized` function such as
  `count()`, `strlen()` or `function_exists()`, because those exclusions cost measurable
  throughput.
- Release notes: native function calls are now qualified. Code outside this repository
  that replaces native functions in `Hypervel\…` namespaces keeps working only for the
  excluded names.
- No entry in `src/docs/porting-from-laravel.md` and no README "Differences From Laravel"
  entry is needed. This is performance work and changes no public contract.

## Follow-up: Removing Exclusions

This work is optional. It improves test quality, not throughput: it removes the static
state in `tests/Ssh/Fixtures/FilesystemFunctions.php` and the replacements' dependence on
being defined before the first call. A name can leave `excluded.php` only after every
replacement of it is gone. For example, `fopen` needs both the `LeasedStream` and the SSH
changes. The stale-name check then removes the name automatically.

| Package | Seam | Names it frees | API impact |
|---|---|---|---|
| Cache and Filesystem | Protected `LockableFile::lockHandle()` and `FileStore::newLockableFile()`; the child-process fixture uses subclasses | `flock` | Two protected methods on Laravel-ported classes; peer parity check required |
| Queue | Protected `Worker::sendSignal()` and `replaceProcess()`, split out of the Hypervel-specific `terminateProcess()` | `posix_kill`, `pcntl_exec` | None for Laravel parity |
| Filesystem | Remove the two `LeasedStream` failure branches, which supported use cannot reach, and their tests. The alternative is to remove `final` and add protected static hooks | `stream_wrapper_register` | Removing tests requires peer consensus |
| SSH | `Hypervel\Ssh\Support\NativeFilesystem`, injected through optional trailing constructor parameters on 11 classes; tests use Double | 12 names | New class and constructor parameters |

Findings from the earlier seam design that still apply:

- Each seam costs 12 to 37 ns per call, and every seam is on a cold path.
- A `self::` call forwards late static binding, so `LeasedStream` hooks reached through
  the private `register()` still run a subclass override.
- With Double, "fail the next call, then pass through" works with
  `allows('fopen')->resolves(...)` and state held in the closure.
  `expects()->times(1)->throws(...)` does not work. Without an `allows()`, the second call
  fails the call limit. With one, the `allows()` absorbs the expected failure.
- Reusing `Hypervel\Filesystem\Filesystem` in SSH would change behavior. Its methods
  suppress warnings with `@` that SSH turns into `SftpException`, and it has no `fopen()`,
  `fclose()` or `tempnam()`.

The full seam design is kept outside the repository in
`/tmp/nf-demo/plan-before-rewrite.md`.

## Rejected Alternatives

| Alternative | Reason |
|---|---|
| Seams before enabling the rule (the earlier version of this plan) | Changes the API of four packages, including Laravel-ported classes, and proposes removing two tests, for no measurable throughput gain. Kept as optional follow-up. |
| A hand-maintained `exclude` list | Drifts from the code. A stale entry silently costs performance. A missing entry only surfaces as a test failure after `lint:fix`. |
| Computing the exclusions inside `.php-cs-fixer.php` on every run | Leaves no committed list to review. Every fixer run pays for the scan, and the fixer config would execute repository scanning code. |
| Excluding whole files from the rule (`notPath` or a second fixer config) | php-cs-fixer has no inline ignore. `notPath` disables every rule for the file, and a second config doubles the lint wiring. Interception crosses files anyway: an override in a test fixture affects calls in a source file. |
| `@internal` directly | The result depends on the extensions loaded where the fixer runs, and contributors cannot pull the private CI image. |
| `@compiler_optimized` alone | Recovers about half of the gain and offers no safety advantage once the checker exists. |
| `@all` | Turns calls to namespaced Hypervel functions into calls to global functions that do not exist. |
| A swappable static proxy for native functions (`Native::fake()`) | Adds static mutable state shared by every coroutine in a worker. |

## Implementation Order

One PR with two commits:

1. **Tooling, config and docs:**
   - `bin/native-functions/` (`sync.php`, `functions.php`, `excluded.php`, `README.md`) and
     `SyncNativeFunctionsTest`;
   - the composer scripts and the CI step;
   - the Finder update and the fixer rule;
   - the `AGENTS.md` updates.
2. **Mechanical rewrite:** only `composer lint:fix` output, 5,091 files (2,720 in `src`,
   2,359 in `tests`). Reviewers can verify it by rerunning the fixer.

Generate `functions.php` in the CI images. If the implementer cannot pull the private image,
the public `phpswoole/swoole` images with the CI extensions installed are a close
substitute, and a maintainer can regenerate in CI later. Missing names only cost
performance.

Land the PR when few large PRs are open. A conflicting branch can rebase by taking its own
side and rerunning `composer lint:fix`.

## Decisions Needed From the Owner

1. Adopt the rule with a pinned function list and generated exclusions (recommended). The
   fallback is `@compiler_optimized` with the same checker.
2. Decide which runtimes generate the list. The union of the PHP 8.4 and 8.5 CI images is
   recommended.
3. Accept that the 16 replaced functions stay unqualified throughout the framework, and
   approve the `AGENTS.md` rule that allows native-function replacement in tests only
   together with an exclusion.
4. Decide whether `skeletons/hypervel` adopts the same rule. The skeleton has its own
   formatter configuration, and application code gains less from it.
5. Decide when to land the PR.
6. Decide whether to schedule the follow-up seams. They are not required.

## Verification

Run every command below sequentially, as `AGENTS.md` requires.

- `./vendor/bin/phpunit --no-progress tests/Foundation/Console/SyncNativeFunctionsTest.php`
  while building the checker.
- `composer check:native-functions`. Expect the 17 names from the Status section.
- After the rewrite commit, run `composer lint` on macOS and in the CI image. Neither run
  should report changes.
- `composer analyse` in full. PHPStan was not run during this investigation.
- Run `composer test:parallel -- --processes=4` over `tests/Cache`, `tests/Filesystem`,
  `tests/Queue` and `tests/Ssh`, then `composer test:testbench` and
  `composer lint:skeletons`. Leave the full suite and the PHP 8.4/8.5 matrix to CI.
- Benchmark against the baseline:
  - wrk A/B with OPcache on macOS, as in the throughput table.
  - The in-process lifecycle on Linux, which has not been measured for `@internal`.
  - Optionally, JIT with several fresh server starts. Single JIT runs on this machine are
    unstable.

**What the investigation covered.** On Swoole nightly, run directory by directory,
unrestricted `@internal` matched the baseline except for the 22 tests listed above. With
the exclusions applied to both `src` and `tests`, Cache, Filesystem, Queue and SSH matched
the baseline exactly. The other directories were not rerun with the exclusions. Their
rewrite is a subset of the unrestricted one, which already matched the baseline.

## Risks and Known Limits

- **Size.** About 5,200 files change in one mechanical commit, mostly in their import
  blocks. Open branches will conflict there. Rerunning the fixer resolves those conflicts,
  but it is still a coordination cost.
- **Exclusions apply everywhere.** A test that replaces `fopen` for SSH keeps `fopen`
  unqualified in every package. The cost is negligible today. A future exclusion of a hot or
  compiler-optimized function would cost more. Any such exclusion appears in the
  `excluded.php` diff, so review can reject it in favor of a seam.
- **Scan limits.** The textual test scan can report a false positive: a method without a
  modifier that has a native name. It misses replacements whose namespace or function name
  is assembled at runtime. In that case the fixer qualifies the call and the test fails in
  CI, so the problem stays visible.
- **Existing fragility stays.** A namespace replacement only works when it is defined before
  the first call from that code, because PHP caches the resolved function. The SSH fixture
  keeps its static failure state. Both are unchanged by this plan, and the follow-up
  removes them.
- **Stale function list.** After a PHP or extension upgrade, new native functions stay
  unqualified until the list is regenerated. This is correct, only slower. CI does not
  detect it; run `--check --runtime` manually in each CI image as part of the upgrade. A
  removed function stays qualified, which is safe.
- **Measurement scope.** The throughput numbers come from one worker on macOS, and gains of
  a few percent moved by one to three points between runs. `@internal` on Linux and with
  JIT is unmeasured.
- **Downstream interception.** Code outside this repository that replaces native functions
  in Hypervel namespaces keeps working only for excluded names. The release notes cover
  this.

## Artifacts

Scratch directories from this investigation, outside the repository:

- `/tmp/hv-http-perf/nf-base`, `nf-co`, `nf-all`, `nf-int`, `nf-ex`: `src` exports of
  `843ca6dd0` with each fixer scope applied. `nf-ex` is pinned + exclusions
  (`nf-cfg/ex.php`).
- `/tmp/hv-http-perf/app-nf-*`: skeleton applications linked to those trees.
  `tools/nf-bench-ex.sh` and `tools/nf-bench-ex-swap.sh` run the base, `@internal` and
  pinned + exclusions comparison, with results in `results-nf-ex-opc.txt`.
  `tools/nf-linux.sh` runs the in-process Linux benchmark.
- `/tmp/hv-http-perf/nf-{base,all,int,intt,ex}-test`: test trees. `nf-ex-test` has the
  exclusion config applied to `src` and `tests` (`nf-cfg/ext.php`). Results are in
  `dirtests-*.log`.
- `/tmp/nf-demo/scan/scan.php`: the exclusion scan prototype.
- `/tmp/nf-demo/inc/`: the check that explicit `include` entries ignore the local
  environment and that `exclude` takes precedence.
- `/tmp/nf-demo/`: also holds the opcode demo, the seam cost benchmark (`proxy-bench.php`),
  the late-static-binding check (`lsb.php`), the Double probes (`double/`) and the internal
  function lists (`env/`).
- `/tmp/nf-demo/plan-before-rewrite.md`: the earlier, seam-based version of this plan.
