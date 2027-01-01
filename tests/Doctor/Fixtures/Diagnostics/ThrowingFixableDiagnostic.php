<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use RuntimeException;

#[DiagnosticMetadata(group: 'testing', name: 'Testing fixable diagnostic throws')]
class ThrowingFixableDiagnostic extends Diagnostic implements Fixable
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        throw new RuntimeException('The fixable diagnostic exploded.');
    }

    /**
     * Apply the diagnostic fix.
     */
    public function fix(DiagnosticResult $result): FixResult
    {
        return FixResult::pass('The diagnostic was fixed.');
    }
}
