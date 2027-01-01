<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Details;
use Hypervel\Support\Modules\ModuleRegistry;

#[DiagnosticMetadata(group: 'modules', name: 'Disabled modules are installed')]
final class DisabledModulesAreInstalled extends Diagnostic
{
    public function __construct(
        private readonly Repository $config,
        private readonly ModuleRegistry $modules,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'none-disabled' => 'No modules are disabled.',
            'all-installed' => 'All disabled modules are installed.',
            'unknown' => Message::make(
                summary: 'One or more disabled module names do not match any installed module.',
                remediation: 'Check `MODULES_DISABLED` and `config/modules.php` for typos or removed modules.',
            )->link(Link::docs('modules')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if ($this->config->array('modules.disabled') === []) {
            return $this->skip('none-disabled');
        }

        $unknown = $this->modules->unknownDisabled();

        if ($unknown === []) {
            return $this->pass('all-installed');
        }

        return $this->warn('unknown')
            ->withDetails(Details::bullets($unknown));
    }
}
