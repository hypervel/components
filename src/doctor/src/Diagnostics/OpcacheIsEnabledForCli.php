<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\PhpRuntime;

use function implode;

final class OpcacheIsEnabledForCli extends Diagnostic
{
    public string $name = 'OPcache is enabled for CLI';

    public string $group = 'environment';

    public function __construct(
        private readonly EnvironmentMode $mode,
        private readonly PhpRuntime $php,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'local' => 'CLI OPcache is not required during development.',
            'enabled' => 'OPcache is enabled for the PHP CLI.',
            'not-loaded' => Message::make(
                summary: 'The Zend OPcache extension is not loaded in production.',
                remediation: 'Load the OPcache extension and set `opcache.enable=1` and `opcache.enable_cli=1` in your CLI `php.ini`, then restart the server.',
            )->link(Link::docs('deployment', 'php-configuration')),
            'disabled' => Message::make(
                summary: 'OPcache is not enabled for the PHP CLI in production.',
                remediation: 'Set `opcache.enable=1` and `opcache.enable_cli=1` in your CLI `php.ini`, then restart the server.',
            )->link(Link::docs('deployment', 'php-configuration')),
            'late-files-uncached' => Message::make(
                summary: 'OPcache is enabled for the PHP CLI, but does not cache files written after the server starts.',
                remediation: 'Set `opcache.file_update_protection=0` in your CLI `php.ini`, then restart the server. Otherwise views compiled while the server runs are parsed again on every render.',
            )->link(Link::docs('deployment', 'php-configuration')),
            'timestamps-validated' => Message::make(
                summary: 'OPcache checks file timestamps in production.',
                remediation: 'Set `opcache.validate_timestamps=0` in your CLI `php.ini` and restart the server on each deployment.',
            )->link(Link::docs('deployment', 'php-configuration')),
            'production-settings' => Message::make(
                summary: 'OPcache checks file timestamps and skips files written after the server starts.',
                remediation: 'Set `opcache.validate_timestamps=0` and `opcache.file_update_protection=0` in your CLI `php.ini` and restart the server on each deployment.',
            )->link(Link::docs('deployment', 'php-configuration')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (! $this->mode->isProduction()) {
            return $this->skip('local');
        }

        if (! $this->php->opcacheLoaded) {
            return $this->fail('not-loaded');
        }

        $enable = $this->php->opcacheEnabled;
        $enableCli = $this->php->opcacheEnabledForCli;

        if (! $enable || ! $enableCli) {
            return $this->fail('disabled')
                ->withDetails(implode(PHP_EOL, [
                    '- opcache.enable = ' . ($enable ? '1' : '0'),
                    '- opcache.enable_cli = ' . ($enableCli ? '1' : '0'),
                ]));
        }

        $fileUpdateProtection = $this->php->opcacheFileUpdateProtection;

        if ($this->php->opcacheValidatesTimestamps) {
            if ($fileUpdateProtection !== 0) {
                return $this->warn('production-settings')
                    ->withDetails(implode(PHP_EOL, [
                        '- opcache.validate_timestamps = 1',
                        '- opcache.file_update_protection = ' . $fileUpdateProtection,
                    ]));
            }

            return $this->warn('timestamps-validated')
                ->withDetails('- opcache.validate_timestamps = 1');
        }

        if ($fileUpdateProtection !== 0) {
            return $this->warn('late-files-uncached')
                ->withDetails('- opcache.file_update_protection = ' . $fileUpdateProtection);
        }

        return $this->pass('enabled');
    }
}
