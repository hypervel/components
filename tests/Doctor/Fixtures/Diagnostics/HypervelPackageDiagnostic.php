<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

#[DiagnosticMetadata(group: 'testing', name: 'Testing diagnostic from a Hypervel package', package: 'hypervel/horizon')]
class HypervelPackageDiagnostic extends Diagnostic
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass('The Hypervel package diagnostic passed.');
    }
}
