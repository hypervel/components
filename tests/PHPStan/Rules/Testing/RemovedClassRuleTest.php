<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing;

use Hypervel\PHPStan\Rules\RemovedClassRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<RemovedClassRule> */
class RemovedClassRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new RemovedClassRule;
    }

    public function testNamesTheReplacementOnceAtTheImport(): void
    {
        $this->analyse([__DIR__ . '/data/removed-class-imports.php'], [
            ['Hypervel\Doctor\Facades\Doctor was removed. Inject Hypervel\Doctor\Doctor.', 7],
            ['Hypervel\JmesPath\Factory was removed. Inject Hypervel\JmesPath\JmesPath.', 8],
        ]);
    }
}
