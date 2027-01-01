<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use RuntimeException;

#[DiagnosticMetadata(group: 'testing', name: 'Testing diagnostic throws')]
class ThrowingDiagnostic extends Diagnostic
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        throw new RuntimeException('The diagnostic exploded.');
    }
}
