<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Hypervel\Ssh\Exceptions\SshExtensionMissingException;
use ReflectionFunction;

use function constant;
use function defined;
use function explode;
use function file_exists;
use function function_exists;
use function getenv;
use function in_array;
use function is_executable;
use function is_string;
use function stream_get_wrappers;

class Doctor
{
    protected const REQUIRED_SSH2_FUNCTIONS = [
        'ssh2_auth_agent',
        'ssh2_auth_password',
        'ssh2_auth_pubkey',
        'ssh2_connect',
        'ssh2_disconnect',
        'ssh2_exec',
        'ssh2_fetch_stream',
        'ssh2_fingerprint',
        'ssh2_hostkey',
        'ssh2_send_eof',
        'ssh2_sftp',
        'ssh2_sftp_chmod',
        'ssh2_sftp_mkdir',
        'ssh2_sftp_rename',
        'ssh2_sftp_rmdir',
        'ssh2_sftp_stat',
        'ssh2_sftp_lstat',
        'ssh2_sftp_realpath',
        'ssh2_sftp_unlink',
        'ssh2_shell',
        'ssh2_shell_resize',
        'ssh2_tunnel',
    ];

    protected const REQUIRED_SSH2_CONSTANTS = [
        'SSH2_FINGERPRINT_RAW',
        'SSH2_FINGERPRINT_SHA256',
        'SSH2_STREAM_STDERR',
    ];

    protected bool $ready = false;

    /**
     * Get a structured SSH runtime capability report.
     *
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return [
            'swoole_version' => defined('SWOOLE_VERSION') ? constant('SWOOLE_VERSION') : null,
            'ssh2_functions_available' => function_exists('ssh2_connect'),
            'ssh2_provider' => $this->ssh2Provider(),
            'swoole_ssh2' => $this->hasSwooleSsh2(),
            'ssh2_api_ready' => $this->hasRequiredSsh2Api(),
            'sftp_stream_wrapper' => in_array('ssh2.sftp', stream_get_wrappers(), true),
            'sha256_fingerprints' => defined('SSH2_FINGERPRINT_SHA256') && defined('SSH2_FINGERPRINT_RAW'),
            'raw_hostkey' => function_exists('ssh2_hostkey'),
            'command_signals' => function_exists('ssh2_send_signal'),
            'rsync_binary' => $this->commandExists('rsync'),
            'ssh_binary' => $this->commandExists('ssh'),
            'ssh_agent_socket' => getenv('SSH_AUTH_SOCK') ?: null,
            'agent_auth_available' => $this->agentAuthAvailable(),
        ];
    }

    /**
     * Assert that the runtime has coroutine-safe SSH support.
     */
    public function assertReady(): void
    {
        if ($this->ready) {
            return;
        }

        if (! $this->hasSwooleSsh2()) {
            throw new SshExtensionMissingException(
                'The SSH package requires Swoole compiled with --with-swoole-ssh2. '
                . 'The coroutine-safe ssh2_* functions must be provided by Swoole, not PECL ext-ssh2.'
            );
        }

        if (! $this->hasRequiredSsh2Api()) {
            throw new SshExtensionMissingException(
                'The SSH package requires the complete Swoole SSH2 function, constant, and stream-wrapper API.'
            );
        }

        $this->ready = true;
    }

    /**
     * Determine if coroutine-safe SSH2 functions are available.
     */
    public function hasSwooleSsh2(): bool
    {
        return $this->ssh2Provider() === 'swoole';
    }

    /**
     * Determine if the complete permanent Swoole SSH2 API is available.
     */
    public function hasRequiredSsh2Api(): bool
    {
        if (! $this->hasSwooleSsh2()) {
            return false;
        }

        foreach (self::REQUIRED_SSH2_FUNCTIONS as $function) {
            if (! function_exists($function)) {
                return false;
            }
        }

        foreach (self::REQUIRED_SSH2_CONSTANTS as $constant) {
            if (! defined($constant)) {
                return false;
            }
        }

        return in_array('ssh2.sftp', stream_get_wrappers(), true);
    }

    /**
     * Get the extension that provides ssh2_connect.
     */
    public function ssh2Provider(): ?string
    {
        if (! function_exists('ssh2_connect')) {
            return null;
        }

        return (new ReflectionFunction('ssh2_connect'))->getExtensionName() ?: null;
    }

    /**
     * Determine if a command exists on PATH.
     */
    protected function commandExists(string $command): bool
    {
        $paths = explode(PATH_SEPARATOR, (string) getenv('PATH'));

        foreach ($paths as $path) {
            if ($path !== '' && is_executable($path . DIRECTORY_SEPARATOR . $command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if process-agent authentication is available.
     */
    protected function agentAuthAvailable(): bool
    {
        $socket = getenv('SSH_AUTH_SOCK');

        return $this->hasSwooleSsh2()
            && is_string($socket)
            && $socket !== ''
            && file_exists($socket);
    }
}
