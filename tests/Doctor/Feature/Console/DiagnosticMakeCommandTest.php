<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Console;

use App\Doctor\Diagnostics\GeneratedFixableDiagnostic;
use App\Doctor\Diagnostics\GeneratedStandardDiagnostic;
use Hypervel\Doctor\DiagnosticDefinition;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Status;
use Hypervel\Support\Facades\File;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Doctor\TestCase;
use LogicException;

class DiagnosticMakeCommandTest extends TestCase
{
    /**
     * Remove generated diagnostics from the disposable application.
     */
    protected function tearDown(): void
    {
        try {
            File::deleteDirectory(app_path('Doctor'));
        } finally {
            parent::tearDown();
        }
    }

    public function testGeneratesADiagnosticClass(): void
    {
        $input = (new ConsoleInput)->confirm('Should the diagnostic offer a fix?', false);

        $this->artisan('make:diagnostic', ['name' => 'HorizonIsRunning'], input: $input)
            ->assertExitCode(0);

        $source = File::get(app_path('Doctor/Diagnostics/HorizonIsRunning.php'));
        $this->assertStringContainsString('declare(strict_types=1);', $source);
        $this->assertStringContainsString('namespace App\Doctor\Diagnostics;', $source);
        $this->assertStringContainsString('class HorizonIsRunning extends Diagnostic', $source);
        $this->assertStringContainsString('public function check(): DiagnosticResult', $source);
        $this->assertStringNotContainsString('Fixable', $source);
    }

    public function testGeneratesAFixableDiagnosticClass(): void
    {
        $this->artisan('make:diagnostic', ['name' => 'HorizonIsRunning', '--fixable' => true])
            ->assertExitCode(0);

        $source = File::get(app_path('Doctor/Diagnostics/HorizonIsRunning.php'));
        $this->assertStringContainsString('declare(strict_types=1);', $source);
        $this->assertStringContainsString('use Hypervel\Doctor\Contracts\Fixable;', $source);
        $this->assertStringContainsString('class HorizonIsRunning extends Diagnostic implements Fixable', $source);
        $this->assertStringContainsString('public function fix(DiagnosticResult $result): FixResult', $source);
    }

    public function testPromptsForTheNameAndFixabilityWhenNoInputIsGiven(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the diagnostic be named?', 'QueueWorkerIsRunning')
            ->confirm('Should the diagnostic offer a fix?', true);

        $this->artisan('make:diagnostic', input: $input)
            ->assertExitCode(0);

        $this->assertStringContainsString('class QueueWorkerIsRunning extends Diagnostic implements Fixable', File::get(app_path('Doctor/Diagnostics/QueueWorkerIsRunning.php')));
    }

    public function testDoesNotPromptForFixabilityWithoutAnInteractiveTerminal(): void
    {
        $this->artisan('make:diagnostic', ['name' => 'MailerIsConfigured', '--no-interaction' => true])
            ->assertExitCode(0);

        $this->assertStringNotContainsString('Fixable', File::get(app_path('Doctor/Diagnostics/MailerIsConfigured.php')));
    }

    public function testDoesNotOverwriteAnExistingDiagnosticWithoutForce(): void
    {
        $input = (new ConsoleInput)->confirm('Should the diagnostic offer a fix?', false);

        $this->artisan('make:diagnostic', ['name' => 'ExistingDiagnostic'], input: $input)
            ->assertExitCode(0);

        File::put(app_path('Doctor/Diagnostics/ExistingDiagnostic.php'), '<?php // original');

        $this->artisan('make:diagnostic', ['name' => 'ExistingDiagnostic', '--fixable' => true])
            ->assertOutputContains('already exists');

        $this->assertSame('<?php // original', File::get(app_path('Doctor/Diagnostics/ExistingDiagnostic.php')));
    }

    public function testUnfinishedDiagnosticCannotPass(): void
    {
        $input = (new ConsoleInput)->confirm('Should the diagnostic offer a fix?', false);

        $this->artisan('make:diagnostic', ['name' => 'GeneratedStandardDiagnostic'], input: $input)
            ->assertExitCode(0);

        require app_path('Doctor/Diagnostics/GeneratedStandardDiagnostic.php');

        $diagnostic = DiagnosticDefinition::for(GeneratedStandardDiagnostic::class);

        $this->assertSame('Generated standard diagnostic', $diagnostic->name);
        $this->assertSame('generated-standard-diagnostic', $diagnostic->group);
        $this->assertThrows((new GeneratedStandardDiagnostic)->check(...), LogicException::class, '::check() is not implemented.');
    }

    public function testUnfinishedFixableDiagnosticCannotClaimSuccess(): void
    {
        $this->artisan('make:diagnostic', ['name' => 'GeneratedFixableDiagnostic', '--fixable' => true])
            ->assertExitCode(0);

        require app_path('Doctor/Diagnostics/GeneratedFixableDiagnostic.php');

        $diagnostic = new GeneratedFixableDiagnostic;
        $this->assertThrows($diagnostic->check(...), LogicException::class, '::check() is not implemented.');
        $this->assertThrows(
            fn () => $diagnostic->fix(new DiagnosticResult(Status::Fail, 'failed')),
            LogicException::class,
            '::fix() is not implemented.',
        );
    }
}
