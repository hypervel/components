<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Doctor\Data;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;

#[DiagnosticMetadata(group: 'storage', name: 'Import directory exists')]
final class DeclaredWithTheAttribute extends Diagnostic
{
    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }
}

final class DeclaredWithPublicMembers extends Diagnostic
{
    public string $name = 'Import directory exists';

    public string $group = 'storage';

    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass();
    }

    public function package(): ?string
    {
        return 'vendor/package';
    }
}

class KeepsPrivateHelpers extends Diagnostic
{
    private string $name = 'helper state';

    public function check(): DiagnosticResult
    {
        return DiagnosticResult::pass($this->name . $this->package());
    }

    private function package(): string
    {
        return 'helper';
    }
}

final class NotADiagnostic
{
    public string $name = 'anything';

    public string $group = 'anything';

    public function package(): string
    {
        return 'anything';
    }
}
