<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\PhpRuntime;

final class PhpAssertionsAreDisabled extends Diagnostic
{
    public string $name = 'PHP assertions are disabled';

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
        if (! $this->mode->isProduction()) {
            return $this->skip('local');
        }

        if ($this->php->assertions !== -1) {
            return $this->warn('not-disabled')
                ->withDetails('- zend.assertions = ' . $this->php->assertions);
        }

        return $this->pass('disabled');
    }
}
