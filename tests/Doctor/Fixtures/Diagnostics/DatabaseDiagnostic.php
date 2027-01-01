<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

#[DiagnosticMetadata(group: 'database', name: 'Database connects')]
class DatabaseDiagnostic extends Diagnostic
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass('The database diagnostic passed.');
    }
}
