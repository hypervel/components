<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default SSH Driver
    |--------------------------------------------------------------------------
    |
    | This option controls the driver used for SSH connections when another
    | driver is not explicitly selected. The package ships with the Swoole
    | driver.
    |
    */

    'driver' => env('SSH_DRIVER', 'swoole'),

    /*
    |--------------------------------------------------------------------------
    | Connection Defaults
    |--------------------------------------------------------------------------
    |
    | These options are used when a connection does not provide its own values.
    | The command timeout limits total runtime, while the read timeout limits
    | how long a command may produce no output. All timeouts are measured in
    | seconds, and connection and authentication timeouts may use fractions.
    |
    */

    'defaults' => [
        'port' => 22,
        'connect_timeout' => (float) env('SSH_CONNECT_TIMEOUT', 10),
        'auth_timeout' => (float) env('SSH_AUTH_TIMEOUT', 10),
        'command_timeout' => (int) env('SSH_COMMAND_TIMEOUT', 60),
        'read_timeout' => (int) env('SSH_READ_TIMEOUT', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Host-Key Verification
    |--------------------------------------------------------------------------
    |
    | The default "accept-new" policy requires your application to bind a
    | persistent KnownHostRepository, which stores the first fingerprint.
    | The "strict" policy requires a pinned or stored fingerprint, while the
    | "none" policy disables verification.
    |
    */

    'host_key' => [
        'policy' => env('SSH_HOST_KEY_POLICY', 'accept-new'),
    ],

    /*
    |--------------------------------------------------------------------------
    | File Transfers
    |--------------------------------------------------------------------------
    |
    | Here you may configure the SFTP stream buffer size in bytes, the default
    | number of concurrent file transfers, and the remote directory used for
    | temporary scripts and files that require elevated permissions.
    |
    */

    'transfers' => [
        'buffer_size' => (int) env('SSH_TRANSFERS_BUFFER_SIZE', 262144),
        'default_concurrency' => (int) env('SSH_TRANSFERS_CONCURRENCY', 4),
        'remote_temp_dir' => env('SSH_TRANSFERS_REMOTE_TEMP_DIR', '/tmp'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connection Pools
    |--------------------------------------------------------------------------
    |
    | Connections are pooled only when explicitly requested with pooled().
    | Each pool belongs to one SSH route and profile, so "max_connections"
    | applies to that pool rather than the whole worker. Named profiles inherit
    | omitted values from the "default" profile.
    |
    | Time values are measured in seconds. Set "heartbeat_interval",
    | "max_idle_time", or "max_lifetime" to null to disable that check.
    | These checks run when a connection is borrowed.
    |
    */

    'pools' => [
        'default' => [
            'max_connections' => 2,
            'min_retained_connections' => 0,
            'connect_timeout' => (float) env('SSH_CONNECT_TIMEOUT', 10),
            'auth_timeout' => (float) env('SSH_AUTH_TIMEOUT', 10),
            'heartbeat_interval' => 30.0,
            'heartbeat_timeout' => 3.0,
            'max_idle_time' => 60,
            'max_lifetime' => 300,
            'wait_timeout' => 3,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Worker Pool Limit
    |--------------------------------------------------------------------------
    |
    | This value limits the total number of pooled SSH sessions managed by one
    | worker across all targets and profiles, including sessions still being
    | established. Set the value to 0 to disable the worker-wide limit.
    |
    */

    'max_pooled_sessions' => (int) env('SSH_MAX_POOLED_SESSIONS', 200),

    /*
    |--------------------------------------------------------------------------
    | Governance and Multi-Tenancy
    |--------------------------------------------------------------------------
    |
    | Redis-backed target and group limits are shared between workers. Target
    | limits cover the destination and each bastion, while group limits apply
    | only to connections assigned to a group. The fan-out limit applies to one
    | multi-host operation in the current worker.
    |
    | Set a target, group, rate, or fan-out limit to 0 to disable it. Wait
    | timeouts may also be 0 to avoid waiting; other timing values must remain
    | positive, and the refresh interval must be shorter than the lease TTL.
    | Wait, rate-window, lease, and refresh values are seconds, while "sleep"
    | is milliseconds.
    |
    | The optional policy may name a class implementing the
    | Hypervel\Ssh\Contracts\ResolvesGovernanceLimits contract.
    |
    */

    'governance' => [
        'redis_connection' => env('SSH_GOVERNANCE_REDIS_CONNECTION', 'default'),
        'per_target_concurrency' => (int) env('SSH_PER_TARGET_CONCURRENCY', 10),
        'per_group_concurrency' => (int) env('SSH_PER_GROUP_CONCURRENCY', 0),
        'per_group_rate' => (int) env('SSH_PER_GROUP_RATE', 0),
        'per_group_rate_window' => (int) env('SSH_PER_GROUP_RATE_WINDOW', 60),
        'fanout_concurrency' => (int) env('SSH_FANOUT_CONCURRENCY', 50),
        'wait_timeout' => (int) env('SSH_GOVERNANCE_WAIT_TIMEOUT', 10),
        'rate_wait_timeout' => (int) env('SSH_GOVERNANCE_RATE_WAIT_TIMEOUT', 10),
        'sleep' => (int) env('SSH_GOVERNANCE_SLEEP', 250),
        'lease_ttl' => (int) env('SSH_GOVERNANCE_LEASE_TTL', 120),
        'lease_refresh_interval' => (int) env('SSH_GOVERNANCE_LEASE_REFRESH_INTERVAL', 30),
        'policy' => env('SSH_GOVERNANCE_POLICY', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | SSH Events
    |--------------------------------------------------------------------------
    |
    | SSH lifecycle and operation events are dispatched only when listeners are
    | registered. Enabling output capture adds stdout and stderr to command
    | events when the command itself is also capturing output.
    |
    */

    'events' => [
        'capture_output' => (bool) env('SSH_EVENTS_CAPTURE_OUTPUT', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rsync
    |--------------------------------------------------------------------------
    |
    | These options configure transfers that use the system rsync and OpenSSH
    | clients. The timeout is measured in seconds. The temporary key directory
    | must be writable; when it is null, the system temporary directory is used.
    |
    | Strict and accept-new verification require an application-managed
    | OpenSSH known-hosts file.
    |
    */

    'rsync' => [
        'binary' => env('SSH_RSYNC_BINARY', 'rsync'),
        'timeout' => (int) env('SSH_RSYNC_TIMEOUT', 3600),
        'temp_key_dir' => env('SSH_RSYNC_TEMP_KEY_DIR', null),
        'known_hosts_file' => env('SSH_RSYNC_KNOWN_HOSTS_FILE', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | SSH Algorithms
    |--------------------------------------------------------------------------
    |
    | Leave this array empty to use libssh2's defaults. Each option accepts a
    | comma-separated string or an array of strings. Cipher, MAC, and compression
    | options apply in both directions unless "crypt", "mac", or "comp" is
    | configured under "client_to_server" or "server_to_client".
    |
    */

    'algorithms' => [
        // 'kex' => ['curve25519-sha256'],
        // 'hostkey' => ['ssh-ed25519'],
        // 'ciphers' => ['aes256-gcm@openssh.com', 'aes256-ctr'],
        // 'macs' => ['hmac-sha2-256-etm@openssh.com'],
        // 'compression' => ['none'],
    ],
];
