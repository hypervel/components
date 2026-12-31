<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Contracts;

use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\FixResult;

interface Fixable
{
    /**
     * Fix the diagnostic.
     */
    public function fix(DiagnosticResult $result): FixResult;
}
