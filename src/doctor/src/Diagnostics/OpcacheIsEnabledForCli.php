<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;

use function extension_loaded;
use function filter_var;
use function implode;
use function ini_get;

class OpcacheIsEnabledForCli extends Diagnostic
{
    public string $name = 'OPcache is enabled for CLI';

    public string $group = 'environment';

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
        if (! EnvironmentMode::current()->isProduction()) {
            return $this->skip('local');
        }

        if (! $this->opcacheLoaded()) {
            return $this->fail('not-loaded');
        }

        $enable = $this->iniFlag('opcache.enable');
        $enableCli = $this->iniFlag('opcache.enable_cli');

        if (! $enable || ! $enableCli) {
            return $this->fail('disabled')
                ->withDetails(implode(PHP_EOL, [
                    '- opcache.enable = ' . ($enable ? '1' : '0'),
                    '- opcache.enable_cli = ' . ($enableCli ? '1' : '0'),
                ]));
        }

        $fileUpdateProtection = $this->fileUpdateProtection();

        if ($this->iniFlag('opcache.validate_timestamps')) {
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

    /**
     * Determine whether the Zend OPcache extension is loaded.
     */
    protected function opcacheLoaded(): bool
    {
        return extension_loaded('Zend OPcache');
    }

    /**
     * Determine whether a boolean PHP INI directive is enabled.
     */
    protected function iniFlag(string $option): bool
    {
        return filter_var(ini_get($option), FILTER_VALIDATE_BOOL);
    }

    /**
     * Get the number of seconds a file must predate the process to be cached.
     */
    protected function fileUpdateProtection(): int
    {
        return (int) ini_get('opcache.file_update_protection');
    }
}
