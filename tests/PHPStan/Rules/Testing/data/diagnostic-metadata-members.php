<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

final class TestDiagnosticDeclaredWithAPublicGroup extends Diagnostic
{
    public string $group = 'testing';

    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }
}
