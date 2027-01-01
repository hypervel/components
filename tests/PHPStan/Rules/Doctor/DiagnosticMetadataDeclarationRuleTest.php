<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Doctor;

use Hypervel\PHPStan\Rules\Doctor\DiagnosticMetadataDeclarationRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

use function sprintf;

/** @extends RuleTestCase<DiagnosticMetadataDeclarationRule> */
class DiagnosticMetadataDeclarationRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new DiagnosticMetadataDeclarationRule;
    }

    public function testRule(): void
    {
        $class = 'Hypervel\Tests\PHPStan\Rules\Doctor\Data\DeclaredWithPublicMembers';
        $tip = "\n    💡 Declare it on the class with #[\\Hypervel\\Doctor\\Attributes\\DiagnosticMetadata(%s: ...)].";

        $this->analyse([__DIR__ . '/data/diagnostic-metadata.php'], [
            ["Diagnostic {$class} declares public \$name, which Doctor does not read." . sprintf($tip, 'name'), 20],
            ["Diagnostic {$class} declares public \$group, which Doctor does not read." . sprintf($tip, 'group'), 20],
            ["Diagnostic {$class} declares public package(), which Doctor does not call." . sprintf($tip, 'package'), 20],
        ]);
    }
}
