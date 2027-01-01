<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;
use RuntimeException;

#[DiagnosticMetadata(group: 'testing', name: 'Testing diagnostic fix throws')]
class ThrowingFixDiagnostic extends Diagnostic implements Fixable
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::fail('The diagnostic failed.')
            ->fixable()
            ->confirmUsing('Fix the testing diagnostic?')
            ->suggest('Apply the testing diagnostic fix.');
    }

    /**
     * Apply the diagnostic fix.
     */
    public function fix(DiagnosticResult $result): FixResult
    {
        throw new RuntimeException('permission denied');
    }
}
