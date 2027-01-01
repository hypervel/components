<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

#[DiagnosticMetadata(group: 'testing', name: 'Testing packaged diagnostic notices', package: 'vendor/package')]
class PackagedNoticeDiagnostic extends Diagnostic
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::notice('The packaged diagnostic noticed.')
            ->suggest('This packaged notice fixture simulates troubleshooting context.');
    }
}
