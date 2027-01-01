<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Fixtures\Diagnostics;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;

#[DiagnosticMetadata(group: 'testing', name: 'Testing diagnostic is fixable locally')]
class LocalOnlyFixableDiagnostic extends Diagnostic implements Fixable
{
    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::fail('The local diagnostic failed.')
            ->fixable(EnvironmentMode::Local)
            ->confirmUsing('Fix the local testing diagnostic?')
            ->suggest('Apply the local testing diagnostic fix.');
    }

    /**
     * Apply the diagnostic fix.
     */
    public function fix(DiagnosticResult $result): FixResult
    {
        return FixResult::pass('The local diagnostic was fixed.');
    }
}
