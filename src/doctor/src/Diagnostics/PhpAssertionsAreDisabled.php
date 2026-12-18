<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;

use function ini_get;

class PhpAssertionsAreDisabled extends Diagnostic
{
    public string $name = 'PHP assertions are disabled';

    public string $group = 'environment';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'local' => 'PHP assertions may be enabled during development.',
            'disabled' => 'PHP assertions are disabled.',
            'not-disabled' => Message::make(
                summary: 'PHP compiles assertions in production.',
                remediation: 'Set `zend.assertions=-1` in your CLI `php.ini`, then restart the server. With `0`, PHP still compiles assertions. With `1`, it also runs them.',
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

        $mode = $this->assertionsMode();

        if ($mode !== -1) {
            return $this->warn('not-disabled')
                ->withDetails('- zend.assertions = ' . $mode);
        }

        return $this->pass('disabled');
    }

    /**
     * Get the configured PHP assertion mode.
     */
    protected function assertionsMode(): int
    {
        return (int) ini_get('zend.assertions');
    }
}
