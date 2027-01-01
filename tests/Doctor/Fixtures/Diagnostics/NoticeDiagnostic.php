<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

#[DiagnosticMetadata(group: 'testing', name: 'Testing diagnostic notices')]
class NoticeDiagnostic extends Diagnostic
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::notice('The diagnostic noticed.')
            ->suggest('This notice fixture simulates troubleshooting context.');
    }
}
