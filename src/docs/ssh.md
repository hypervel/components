# SSH

- [Introduction](#introduction)
- [Requirements](#requirements)
- [Configuration](#configuration)
- [Connections](#connections)
    - [Authentication](#authentication)
    - [Host Key Verification](#host-key-verification)
    - [Pooling and Reuse](#pooling-and-reuse)
    - [Algorithm Policy](#algorithm-policy)
- [Running Commands](#running-commands)
    - [Command Results](#command-results)
    - [Streaming Output](#streaming-output)
    - [Environment Variables](#environment-variables)
    - [Sudo](#sudo)
    - [Scripts](#scripts)
- [File Transfers](#file-transfers)
    - [SFTP](#sftp)
    - [Uploading and Downloading Files](#uploading-and-downloading-files)
    - [Directory Uploads and Sync](#directory-uploads-and-sync)
    - [Rsync](#rsync)
- [Tunnels and Forwarding](#tunnels-and-forwarding)
- [Bastions](#bastions)
- [Interactive Terminals](#interactive-terminals)
- [Key Management](#key-management)
- [Multi-Host Fan-Out](#multi-host-fan-out)
- [Governance and Multi-Tenancy](#governance-and-multi-tenancy)
- [Events](#events)
- [Testing](#testing)
    - [Faking SSH](#faking-ssh)
    - [Integration Tests](#integration-tests)
- [Benchmarks and Soak Testing](#benchmarks-and-soak-testing)
    - [Running Benchmark and Soak Commands](#running-benchmark-and-soak-commands)
    - [Benchmark Scenarios](#benchmark-scenarios)
    - [Soak Scenarios](#soak-scenarios)
    - [Automation and Cleanup](#automation-and-cleanup)
- [Runtime Diagnostics](#runtime-diagnostics)
- [Limitations](#limitations)

<a name="introduction"></a>
## Introduction

Hypervel SSH provides an expressive, coroutine-safe API for running commands, transferring files, synchronizing directories, creating tunnels, opening terminals, using rsync, and managing SSH keys.

The package uses Swoole's coroutine SSH2 support. While an SSH operation is waiting for network I/O, other coroutines may continue running. This makes it practical to work with many servers concurrently without starting a separate operating-system process for every command.

<a name="requirements"></a>
## Requirements

Install the package with Composer:

```shell
composer require hypervel/ssh
```

The SSH transport requires Swoole 6.3 with native SSH2 support. When building Swoole, include this option alongside the ones Hypervel requires:

```shell
--with-swoole-ssh2
```

The coroutine-safe `ssh2_*` functions must be provided by the `swoole` extension, not by PECL `ext-ssh2`. You may inspect the current worker's SSH support using the `doctor` method:

```php
Ssh::doctor()->report();
Ssh::doctor()->assertReady();
```

The `report` method returns the available SSH capabilities. The `assertReady` method throws an exception when the installed Swoole build does not provide everything required by the package. The package runs this check automatically before opening a connection, so an incomplete build fails before any connection is made. A successful check is cached for the lifetime of the worker.

<a name="configuration"></a>
## Configuration

The package configuration is published as `config/ssh.php`:

```shell
php artisan vendor:publish --tag=ssh-config
```

This file contains connection defaults, transfer settings, pool profiles, concurrency and rate limits, event settings, rsync options, and SSH algorithm preferences.

Credentials should not be placed in configuration files. Store them securely in your application data store and pass them through the connection API.

Named pool profiles define the connection and authentication timeouts for pooled connections. If you need different timeouts for one connection, call `fresh()` before using `connectTimeout()` or `authTimeout()`:

```php
Ssh::to($node)
    ->fresh()
    ->connectTimeout(5)
    ->authTimeout(5)
    ->run('uptime');
```

<a name="connections"></a>
## Connections

Create a pending SSH connection with `Ssh::to`:

```php
use Hypervel\Ssh\Facades\Ssh;

$result = Ssh::to('node.example.com')
    ->port(22)
    ->as('deploy')
    ->usingKey($privateKey, passphrase: $passphrase)
    ->verifyFingerprint($hostFingerprint)
    ->timeout(60)
    ->run('uptime');
```

`Ssh::to` also accepts an object implementing `Hypervel\Ssh\Contracts\SshTarget`. Fluent calls override values returned by the target object.

For a group of operations against one host, use a scoped session:

```php
Ssh::to($node)->usingKey($key)->session(function ($ssh) {
    $ssh->run('mkdir -p /srv/app/releases/42');
    $ssh->upload('/tmp/app.tar.gz', '/tmp/app.tar.gz');
    $ssh->run('tar -xzf /tmp/app.tar.gz -C /srv/app/releases/42');
});
```

The connection is released automatically when the callback finishes, even if the callback throws an exception.

A live `Session` belongs to the coroutine that opened it. When using `parallel()`, open a separate session inside each branch instead of sharing one `Session` instance.

While an SSH operation waits on the server, such as connecting, running a command, transferring a file or reading from a terminal or tunnel, the coroutine's idle database sessions return to their pools, as they do before Hypervel HTTP client requests. Transactions keep their sessions; see [releasing and pinning connections](https://hypervel.org/docs/database#releasing-and-pinning-connections).

<a name="authentication"></a>
### Authentication

Use private keys, passwords, or the worker's SSH agent:

```php
Ssh::to($node)->as('deploy')->usingKey($privateKey, passphrase: $passphrase);
Ssh::to($node)->as('deploy')->usingPassword($password);
Ssh::to($node)->as('deploy')->usingAgent();
```

Agent authentication uses the worker's `SSH_AUTH_SOCK`. The Swoole/libssh2 driver cannot select a per-tenant agent socket or identity. Tenant credentials should be passed as private keys or passwords from your application's data store.

<a name="host-key-verification"></a>
### Host Key Verification

Host-key verification is controlled by `HostKeyPolicy`:

```php
Ssh::to($node)->verifyFingerprint('SHA256:...');
Ssh::to($node)->acceptNewHostKeys();
Ssh::to($node)->withoutHostKeyVerification();
Ssh::to($node)->verifyHostKeyUsing(fn ($fingerprint, $target) => true);
```

`strict` requires a stored or explicitly pinned fingerprint. `accept-new` captures the first fingerprint and verifies future connections. `none` disables verification and should be chosen explicitly.

Applications using `accept-new` must bind `KnownHostRepository` to persist accepted host keys in their own schema. A pinned fingerprint, custom verifier, or explicit `none` policy does not require a repository.

<a name="pooling-and-reuse"></a>
### Pooling and Reuse

Nested calls to `session()` for the same connection reuse the outer session and its settings. If the inner call requests a different command timeout, read timeout, operation ID, correlation ID, or concurrency or rate limit, it opens a separate session and inherits the other explicit settings. With a per-target limit of one, the outer session holds the only slot. Set shared timeouts on the outer session, or finish its callback before opening a session with different settings.

Warm reuse across scopes is opt-in:

```php
Ssh::to($node)->usingKey($key)->pooled()->run('uptime');
Ssh::to($node)->usingKey($key)->pooled('hot-nodes')->session(fn ($ssh) => ...);
```

Pooled connections are reused only when the destination, credentials, bastions, group, host-key verification, algorithms, timeouts, and pool profile match. This prevents a connection from being reused across different tenants, routes, or security policies.

Connections that use a custom host-key verification callback are not pooled because callbacks cannot be compared safely.

The `ssh.max_pooled_sessions` option limits the number of pooled SSH sessions in each worker, including connections that are still being established. When the limit is reached, an idle session may be closed to make room for a new one.

Idle and lifetime limits are checked when a pooled connection is borrowed. The pool profile's `heartbeat_interval` controls remote health checks; `heartbeat_timeout` limits how long each check may take. Set `heartbeat_interval`, `max_idle_time`, or `max_lifetime` to `null` to disable that check. Warm borrows make no extra network request until a heartbeat is due.

SSH pools do not support `idle_check_interval` because health checks require an active checkout. Leave it unset or set it to `null`.

<a name="algorithm-policy"></a>
### Algorithm Policy

You may configure key exchange, host-key, cipher, MAC, and compression preferences when your servers require a specific SSH algorithm policy:

```php
use Hypervel\Ssh\Algorithms\{Cipher, KeyExchange, Mac, SshAlgorithms};

Ssh::to($node)->algorithms(function (SshAlgorithms $algorithms) {
    $algorithms
        ->keyExchange(KeyExchange::Curve25519Sha256)
        ->ciphers(Cipher::Aes256Gcm, Cipher::Aes256Ctr)
        ->macs(Mac::HmacSha2_256Etm);
})->run('uptime');
```

The algorithm methods accept package enums or individual string values. For a vendor-specific, comma-separated algorithm list, use the corresponding raw method, such as `rawCiphers()`. Connections with different algorithm policies are never pooled together.

<a name="running-commands"></a>
## Running Commands

Run raw commands directly:

```php
$result = Ssh::to($node)->usingKey($key)->run('systemctl status app');
```

For user input or interpolated values, use the command builder:

```php
$ssh->command('systemctl')->arg('restart')->arg($service)->run();
```

<a name="command-results"></a>
### Command Results

Command results expose stdout, stderr, and the exit code:

```php
$result->successful();
$result->failed();
$result->exitCode();
$result->output();
$result->errorOutput();
$result->throw();
```

<a name="streaming-output"></a>
### Streaming Output

Pass a callback to receive output chunks:

```php
$output = function ($type, $chunk) {
    logger()->info($chunk, ['stream' => $type->value]);
};

$ssh->run('deploy.sh', $output);
```

Captured output is retained in the `CommandResult` by default. Disable capture for unbounded output while keeping the callback stream:

```php
$result = $ssh->run('journalctl -f', $output, capture: false);
```

With capture disabled, `output()` and `errorOutput()` are empty and command events contain `null` stdout and stderr values. The same applies to `runAsync()`, which returns a worker-local handle:

```php
$operation = $ssh->runAsync('deploy.sh', $output, capture: false);
$result = $operation->wait();
```

Each call to `wait()` returns the same `CommandResult` or throws the operation's failure.

<a name="environment-variables"></a>
### Environment Variables

Environment variables are applied as an inline shell prefix:

```php
$ssh->run('deploy.sh', env: ['RELEASE_ID' => $releaseId]);
```

This avoids relying on SSH `AcceptEnv`, which is often disabled on servers.

<a name="sudo"></a>
### Sudo

Run commands through sudo:

```php
$ssh->run('systemctl restart nginx', sudo: true);
$ssh->sudo(password: $sudoPassword)->run('systemctl restart nginx');
$ssh->sudo(user: 'postgres')->run('psql -c "select 1"');
$ssh->sudo(password: $sudoPassword, tty: true)->run('id');
```

Sudo passwords are sent through stdin with `sudo -S`; they are never placed in the command string.

If password-backed sudo authentication fails, a `SudoAuthenticationException` is thrown.

With `tty: true`, a command receives input through a pseudo-terminal. Hypervel sends the usual Ctrl-D end-of-input key when it finishes writing. For a program that switches its terminal to raw mode or changes the EOF key, use an [interactive terminal](#interactive-terminals) to control the bytes you send.

<a name="scripts"></a>
### Scripts

Scripts run through stdin by default:

```php
$ssh->script($contents)
    ->shell('/bin/bash')
    ->args([$releaseId])
    ->env(['APP_ENV' => 'production'])
    ->run();
```

If the script needs a path on disk, run it as a temporary remote file:

```php
$ssh->script($contents)->asTemporaryFile()->run();
```

Temporary scripts are created under `ssh.transfers.remote_temp_dir` by default, given restrictive permissions, and deleted automatically after they run. You may pass a directory to `asTemporaryFile` to override the configured location when it is mounted with `noexec` or is not writable by the SSH user:

```php
$ssh->script($contents)->asTemporaryFile('/srv/app/tmp')->run();
```

<a name="file-transfers"></a>
## File Transfers

<a name="sftp"></a>
### SFTP

Use an SFTP handle within a session-scoped callback:

```php
$ssh->sftp(function ($sftp) use ($contents) {
    $sftp->put('/tmp/config.json', $contents);
    $remoteContents = $sftp->get('/tmp/config.json');
    $sftp->exists('/tmp/config.json');
    $sftp->delete('/tmp/config.json');
    $sftp->makeDirectory('/srv/app', recursive: true);
    $sftp->files('/srv/app');
});
```

Relative SFTP paths start in the SSH user's login directory.

The SFTP handle is closed automatically when the callback finishes, even if the callback throws an exception. Do not return the `$sftp` object from the callback or use it after the callback has finished.

<a name="uploading-and-downloading-files"></a>
### Uploading and Downloading Files

Use `upload` and `download` to transfer individual files:

```php
$ssh->upload('/local/archive.tar.gz', '/tmp/archive.tar.gz');
$ssh->download('/var/log/app.log', '/local/app.log');
```

Downloads replace the local destination only after the complete file has been received. If a download fails, an existing destination is left unchanged. Atomic uploads apply requested read, write, and execute permissions before writing any contents. If you omit the mode, Hypervel copies those permissions when the server reports them for an existing regular file. If the lookup fails, including when the destination does not exist, the upload uses the server’s default creation permissions. If the server returns an entry without enough information to identify its type and permissions, the upload fails before writing.

If the SFTP server refuses to replace an existing file, Hypervel tries `mv -f -T` through the same SSH connection. This fallback requires shell access, a compatible `mv`, and the same paths in SFTP and the shell. If replacement is unavailable, the upload fails and the original file stays in place.

To write a file that requires elevated permissions, upload it through `sudo`. The package first uploads to a user-owned temporary path, installs the file with `sudo`, and then removes the temporary file. The temporary directory defaults to `ssh.transfers.remote_temp_dir`:

```php
$ssh->upload(
    '/local/nginx.conf',
    '/etc/nginx/nginx.conf',
    sudo: true,
    mode: 0644,
    owner: 'root:root',
    sudoPassword: $sudoPassword,
);

$ssh->sudo(password: $sudoPassword)->upload(
    '/local/nginx.conf',
    '/etc/nginx/nginx.conf',
    mode: 0644,
    owner: 'root:root',
);
```

Sudo passwords are sent through stdin and are not placed in the command string.

<a name="directory-uploads-and-sync"></a>
### Directory Uploads and Sync

Upload a directory recursively:

```php
Ssh::to($node)->usingKey($key)
    ->uploadDirectory('/local/app', '/srv/app', concurrency: 5);
```

Synchronize a directory by uploading changed files and optionally deleting remote files that no longer exist locally:

```php
Ssh::to($node)->usingKey($key)
    ->sync('/local/app', '/srv/app', concurrency: 5, delete: true, checksum: true);
```

Directory uploads and syncs preserve empty directories. Parallel file transfer uses separate SSH sessions per concurrent branch. The destination directory may itself be a symbolic link. Directory uploads and syncs do not descend through symbolic links inside that directory.

<a name="rsync"></a>
### Rsync

For resumable delta transfers, use rsync:

```php
Ssh::to($node)->as('deploy')->usingKey($key)
    ->rsync('/local/app/', '/srv/app')
    ->archive()
    ->delete()
    ->partial()
    ->compress()
    ->exclude('.git')
    ->run();
```

Rsync uses the [Process package](/docs/{{version}}/processes) and the system `rsync` and `ssh` binaries. When you provide an in-memory private key, the package writes it to a temporary `0600` identity file and removes the file after the process finishes.

Rsync follows the same target and group limits as other SSH operations. Its timeout defaults to `ssh.rsync.timeout`. Use `timeout($seconds)` for one transfer or `forever()` to disable the timeout. If the operation loses its concurrency slot, the running process is stopped.

Rsync uses OpenSSH for host-key verification. For `strict` or `accept-new`, specify your OpenSSH known-hosts file with `ssh.rsync.known_hosts_file` or `knownHostsFile($path)`. The application's `KnownHostRepository` binding applies to native SSH connections.

With `accept-new`, OpenSSH can continue the transfer if it cannot save a new host key. To require a trusted key before transferring files, provision the host key and use `strict`.

Rsync does not support password credentials, bastions, pinned SHA-256 fingerprints, or custom host-key callbacks. Use [SFTP directory sync](#directory-uploads-and-sync) when you need one of these features.

<a name="tunnels-and-forwarding"></a>
## Tunnels and Forwarding

Open a direct tunnel to a service reachable from the SSH server:

```php
$tunnel = Ssh::to($node)->usingKey($key)->tunnel('127.0.0.1', 5432);
$tunnel->write($bytes);
$bytes = $tunnel->read();
$tunnel->close();
```

Create a local forward:

```php
$forward = Ssh::to($bastion)->usingKey($key)
    ->forwardLocal('127.0.0.1:0', '10.0.4.20:5432')
    ->start();

$address = $forward->address();

$forward->stop();
```

Use port `0` to let the operating system choose an available local port. Call `address()` after `start()` to retrieve the selected address as a `host:port` string.

Each client accepted by a local forward uses its own SSH session. A live tunnel remains attached to its session until it is closed, so you should not share one tunnel between concurrent coroutines.

<a name="bastions"></a>
## Bastions

Route a connection through one or more jump hosts with `through`:

```php
Ssh::to($node)
    ->as('deploy')
    ->usingKey($key)
    ->through($bastion)
    ->run('uptime');
```

Build a nested route by configuring one bastion through another:

```php
$outerBastion = Ssh::to($edge)->as('deploy')->usingKey($key);
$innerBastion = Ssh::to($gateway)->as('deploy')->usingKey($key)
    ->through($outerBastion);

Ssh::to($node)
    ->as('deploy')
    ->usingKey($key)
    ->through($innerBastion)
    ->run('uptime');
```

Each bastion may be a host string, an `SshTarget`, or a configured `PendingConnection`. Bastion identity participates in the pool key, so a session reached through one jump chain is not reused for another.

<a name="interactive-terminals"></a>
## Interactive Terminals

Open a PTY-backed terminal:

```php
$terminal = Ssh::to($node)->usingKey($key)
    ->terminal(term: 'xterm-256color', width: 120, height: 40);

$terminal->write($input);
$chunk = $terminal->read();
$terminal->resize(160, 48);
$terminal->close();
```

Always close the terminal when you have finished using it. Closing a terminal releases its SSH session. Live terminals cannot be serialized or shared between concurrent coroutines.

<a name="key-management"></a>
## Key Management

The `Keys` namespace is transport-independent and works without SSH2 support in the Swoole build.

```php
use Hypervel\Ssh\Keys\{KeyPair, KeyType, PrivateKey, PublicKey, SshKey};

$public = PublicKey::fromString($uploadedPublicKey);
$public->fingerprint()->sha256();
$public->type();
$public->comment();

$private = PrivateKey::fromString($uploadedPrivateKey, passphrase: $passphrase);
$private->publicKey();
$private->fingerprint();

$pair = KeyPair::generate(KeyType::Ed25519, comment: 'deploy@example');
$download = $pair->privateKey()->toOpenSsh(
    passphrase: $passphrase,
    comment: 'deploy@example',
);
$key = SshKey::fromString($pastedKey, passphrase: $passphrase);
```

> [!WARNING]
> Importing or exporting a passphrase-protected OpenSSH key is intentionally CPU intensive. Parse an encrypted key once and reuse the resulting `PrivateKey` for related operations.

For unattended use, you may import an uploaded key once, export it without its original passphrase, and store the result in an Eloquent `encrypted` attribute. The key is then protected by your application's `APP_KEY`, and the upload passphrase may be discarded. When the key is needed, parse the decrypted value once and reuse the resulting `PrivateKey` for the related session or fan-out operation.

`KeyFingerprint` identifies an auth key. `HostKeyFingerprint` identifies a server. They are separate types.

<a name="multi-host-fan-out"></a>
## Multi-Host Fan-Out

Run a command across many targets:

```php
$results = Ssh::pool($nodes)
    ->concurrency(100)
    ->run('apt-get update');
```

Result keys match the input keys, including sparse numeric keys and duplicate targets. If you do not call `concurrency()`, the package uses the lowest positive fan-out limit configured for any target. When no target provides a limit, the configured default is used.

A command that reaches a host and exits unsuccessfully remains a keyed `CommandResult`; inspect it with `failed()` or `throw()`. A connection, authentication, or other transport failure throws `ParallelExecutionException`, which keeps the completed results and failures under their original keys:

```php
use Hypervel\Coroutine\Exceptions\ParallelExecutionException;

try {
    $results = Ssh::pool($nodes)->run('uptime');
} catch (ParallelExecutionException $exception) {
    $results = $exception->getResults();
    $failures = $exception->getThrowables();
}
```

<a name="governance-and-multi-tenancy"></a>
## Governance and Multi-Tenancy

Use a group key to separate tenants or workloads:

```php
Ssh::to($node)->group('tenant:'.$tenantId)->usingKey($key)->run('uptime');
```

Connections from different groups are never pooled together. The group also scopes concurrency limits, rate limits, cancellation, and event metadata. Single-tenant applications may omit `group()`.

The package limits SSH activity, but it does not schedule jobs. Your application remains responsible for queued and running job state. The available SSH limits are:

- per-target concurrency;
- per-group concurrency;
- per-group rate limits;
- fan-out concurrency for one multi-host operation.

Per-target limits apply to the destination and every bastion in the route. When several connections use the same bastion, they share its limit. Each session acquires the group concurrency limit once, and each SSH operation spends at most one group rate-limit token. Neither is multiplied by the number of bastions.

Shared concurrency and rate limits use Redis. A concurrency slot is kept while a session is in use. Opening a session does not spend a rate-limit token, but each command, transfer, terminal, or tunnel opened through that session does.

Override limits for one run:

```php
Ssh::to($node)
    ->group('tenant:'.$tenantId)
    ->limits(perTarget: 5, perGroup: 100, rate: 300, rateWindow: 60, fanout: 25)
    ->run('uptime');
```

For dynamic limits, configure `ssh.governance.policy` with a class that implements `Hypervel\Ssh\Contracts\ResolvesGovernanceLimits`. The resolver receives the target and group and returns a `GovernanceLimits` value object. Limits set on a connection override the resolver, and the resolver overrides the configuration defaults.

Cancel all in-flight async operations for a group owned by the current worker:

```php
$operation = Ssh::to($node)->group('runbook:42')->runAsync('long-command');
Ssh::cancelLocalGroup('runbook:42');
```

Cancellation is local to the current worker. To cancel work running in another worker, route the request to the worker that owns it.

<a name="events"></a>
## Events

The package dispatches events for commands, transfers, directory sync, rsync, sessions, tunnels, terminals, and host keys. Events are only created when listeners are registered.

`SessionConnected` is dispatched when a session is opened, and `SessionDisconnected` when it is released. Closing an idle pooled connection later does not dispatch another session event. The connected event's `reused` value is `true` only when an existing pooled connection is reused without reconnecting. Operation and correlation IDs always belong to the current session.

Command output is not included in event payloads unless `ssh.events.capture_output` is enabled. It remains null when the command itself runs with `capture: false`.

<a name="testing"></a>
## Testing

<a name="faking-ssh"></a>
### Faking SSH

Use `Ssh::fake()` to test application code without an SSH server or Redis:

```php
Ssh::fake([
    'uptime' => CommandResult::success('up 42 days'),
]);

Ssh::to('node.internal')->run('uptime');

Ssh::assertRan('uptime');
Ssh::assertRanTimes('uptime', 1);
Ssh::assertDidntRun('hostname');
```

The fake provides an isolated local filesystem for SFTP. You may seed and inspect remote files through the normal callback API:

```php
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\ParallelTesting;

$localDirectory = ParallelTesting::tempDir('DeployTest');
(new Filesystem)->ensureDirectoryExists($localDirectory);
$localLogPath = $localDirectory.'/app.log';

Ssh::to('node.internal')->session(function ($ssh) {
    $ssh->sftp(function ($sftp) {
        $sftp->makeDirectory('/var/log', recursive: true);
        $sftp->put('/var/log/app.log', 'application log');
    });
});

Ssh::to('node.internal')->download('/var/log/app.log', $localLogPath);

Ssh::assertDownloaded('/var/log/app.log', $localLogPath);
Ssh::assertDidntDownload('/var/log/missing.log', $localDirectory.'/missing.log');
```

Uploads, downloads, directory uploads, and directory syncs use the same transfer code as real SSH connections. They return actual byte counts and directory results, dispatch the normal transfer events, and are recorded only after they succeed. A download writes to the local path supplied by your test, so use a scratch directory. Downloading a remote path that has not been seeded throws an `SftpException`. Use `Ssh::assertDidntDownload()` to prove a failed transfer left no recorded download.

For a sudo upload, the fake writes the final path and mode without running the internal install command. It does not model remote file ownership.

Remote state is shared by connections to the same host and port, including connections that use different users or governance groups. A different port has separate state. The configured remote temporary directory is created automatically; create any other parent directories your test needs.

You may assert successful transfers and rsync operations:

```php
Ssh::assertUploaded('/local/archive.tar.gz', '/tmp/archive.tar.gz');
Ssh::assertUploadedDirectory('/local/app', '/srv/app');
Ssh::assertSyncedTo('/local/app', '/srv/app');
Ssh::assertRsyncRan(fn ($rsync) => $rsync->deleteEnabled());
```

The local fake cannot reproduce an interrupted remote directory listing caused by a transport failure. Use the integration tests when you need to exercise native stream behavior.

<a name="integration-tests"></a>
### Integration Tests

Real SSH integration tests are opt-in and run as part of the normal parallel test suite when `SSH_TEST_HOST` is set. Configure `SSH_TEST_USERNAME` and either `SSH_TEST_PRIVATE_KEY_PATH` or `SSH_TEST_PASSWORD`. The `SSH_TEST_PORT` value defaults to `22`. When the primary key is encrypted, also set `SSH_TEST_PRIVATE_KEY_PASSPHRASE`.

The integration tests use Redis for concurrency and rate limits. Set `REDIS_HOST`, and make sure `REDIS_TEST_DB_MIN` and `REDIS_TEST_DB_MAX` provide at least one database for each parallel test worker.

Additional variables enable RSA, ECDSA, encrypted-key, sudo, tenant-isolation, fan-out, and bastion tests. The [SSH integration fixture](https://github.com/hypervel/components/tree/0.4/tests/Integration/Ssh/Fixtures) runs three SSH servers and Redis with Docker Compose. It supplies the credentials and a TCP echo service for forwarding tests.

Agent authentication tests create an isolated `ssh-agent` when `ssh-agent` and `ssh-add` are installed.

<a name="benchmarks-and-soak-testing"></a>
## Benchmarks and Soak Testing

The `ssh:benchmark` command measures SSH latency and throughput. The `ssh:soak` command repeatedly runs real SSH workloads to expose resource leaks and cleanup problems.

Both commands connect to real servers and may create temporary local and remote files. They ask for confirmation before starting unless you pass `--force`.

You may prevent the commands from running in production:

```php
use Hypervel\Ssh\Console\BenchmarkCommand;
use Hypervel\Ssh\Console\SoakCommand;

BenchmarkCommand::prohibit($this->app->isProduction());
SoakCommand::prohibit($this->app->isProduction());
```

The `--force` option skips confirmation, but it cannot bypass `prohibit()`. You may also leave the commands enabled when you need to test real servers, check an SSH or Swoole upgrade, or measure capacity.

<a name="running-benchmark-and-soak-commands"></a>
### Running Benchmark and Soak Commands

Both commands accept one or more destinations as `host`, `host:port`, or `[IPv6]:port`, plus a required `--username`. Choose exactly one authentication method:

```shell
php artisan ssh:benchmark node-a:22 node-b:22 --username=deploy --identity=/secure/deploy-key
php artisan ssh:soak node-a:22 --username=deploy --agent
php artisan ssh:benchmark node-a:22 --username=deploy --password
```

The `--password` option prompts privately for the login password. Use `--key-passphrase` with `--identity` to prompt privately for the key's passphrase. An encrypted key is parsed once after confirmation, and that time is reported separately from the SSH measurements. Secrets and credential fingerprints are not included in command output.

Use `--fingerprint=endpoint=SHA256:...` to pin a destination or bastion. Each mapping must match a configured endpoint. Endpoints without a mapping use the application's configured host-key policy and `KnownHostRepository`. The commands never disable host-key verification automatically.

Use `--through=user@host:port` for each bastion, ordered from the outermost hop to the innermost. Bastions use the selected credential and group.

<a name="benchmark-scenarios"></a>
### Benchmark Scenarios

| Scenario | Measurement |
| --- | --- |
| `fresh` | Opens a new connection, runs a command, and disconnects for each round. |
| `pooled` | Reuses a warm pooled connection after the warmup rounds. |
| `fanout` | Runs a concurrent command across all supplied targets. |
| `transfer` | Uploads and downloads a verified payload. |
| `tunnel` | Sends a verified payload in both directions through a direct tunnel. |

Without `--scenario`, the command runs `fresh`, `pooled`, `fanout`, and `transfer`. Use `--rounds` to set the number of measured rounds per scenario and `--warmups` to set the unmeasured warmup rounds. The `--capture=off|on|both` option compares commands with and without output capture. A benchmark may contain at most 10,000 measured samples.

The `tunnel` scenario requires an echo server supplied through `--echo=host:port`.

<a name="soak-scenarios"></a>
### Soak Scenarios

| Scenario | What it does |
| --- | --- |
| `commands` | Repeated pooled commands without retaining output. |
| `transfers` | Repeated SFTP uploads, downloads, verification, and cleanup. |
| `forwarding` | Repeated local forwards with verified traffic in both directions. |
| `async-cancel` | Starts and cancels async commands, then waits for their cleanup. |
| `pool-eviction` | Forces idle pooled sessions to be replaced under a configured session limit. |
| `bastion-churn` | Repeatedly opens and closes fresh connections through bastions. |
| `mixed` | Repeats commands, transfers, forwarding, and async cancellation. |

Without `--scenario`, the command runs `commands`, `transfers`, and `async-cancel`. The `--duration` and `--iterations` options apply separately to each scenario. Running several scenarios therefore increases the total duration.

The `forwarding` and `mixed` scenarios require `--echo`, while `bastion-churn` requires at least one `--through` option. The `pool-eviction` scenario requires a positive `ssh.max_pooled_sessions` value, enough iterations to exceed that limit, and a `--concurrency` value no greater than the limit.

The command keeps at most 10,000 latency samples for each reporting window while still counting every operation, failure, and transferred byte. Reports include PHP memory, process memory (RSS) and open file descriptors on Linux, coroutine count, and pooled-session reservations.

<a name="automation-and-cleanup"></a>
### Automation and Cleanup

Both commands use unique local and remote temporary directories. When interrupted by `SIGINT` or `SIGTERM`, they stop starting new work, finish the active batch, remove their temporary data, stop local forwards, and close every SSH pool. An interrupted run reports its completed measurements, sets `interrupted` in JSON output, and exits with a nonzero status. The command also fails when an operation, data verification, session limit, or cleanup check fails.

Use `--json --force` for automation. JSON is written to stdout and warnings to stderr. The package does not define a universal performance threshold because results depend on the hosts, route, encryption, payload, and machine running the command.

<a name="runtime-diagnostics"></a>
## Runtime Diagnostics

Use `Ssh::doctor()` to inspect the current worker's SSH support:

```php
$report = Ssh::doctor()->report();
```

The `report` method returns a structured capability report. Use `assertReady()` in deployment checks when your application requires live SSH connections.

The package and Swoole's SSH2 support hide passwords, private keys, passphrases, sudo input, script contents, and direct SFTP contents from their own exception traces and debug output. PHP's generic file and stream functions manage their own trace metadata and may include arguments in failures outside the package's control.

<a name="limitations"></a>
## Limitations

SCP is not exposed. Use SFTP for SSH-native file operations and rsync for resumable delta transfer.

The libssh2 driver does not support GSSAPI/Kerberos, ProxyCommand-style transports, agent forwarding, per-tenant agent sockets, or OpenSSH certificate authentication.

SFTP file transfers cannot resume partway through a file. Use rsync with `partial()` when a transfer must be resumable.
