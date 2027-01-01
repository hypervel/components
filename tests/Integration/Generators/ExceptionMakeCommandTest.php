<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

class ExceptionMakeCommandTest extends TestCase
{
    protected $files = [
        'app/Exceptions/FooException.php',
    ];

    public function testItCanGenerateExceptionFile(): void
    {
        $this->artisan('make:exception', ['name' => 'FooException'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Exceptions;',
            'use Exception;',
            'class FooException extends Exception',
        ], 'app/Exceptions/FooException.php');

        $this->assertFileNotContains([
            'public function report()',
            'public function render(',
        ], 'app/Exceptions/FooException.php');
    }

    public function testQualifiedNameCannotOverwriteAnExistingException(): void
    {
        $this->artisan('make:exception', ['name' => 'FooException', '--report' => true])->assertSuccessful();
        $this->artisan('make:exception', ['name' => 'App\Exceptions\FooException'])->assertFailed();

        $this->assertFileContains(['public function report()'], 'app/Exceptions/FooException.php');
    }

    public function testItCanGenerateExceptionFileWithReportOption(): void
    {
        $this->artisan('make:exception', ['name' => 'FooException', '--report' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Exceptions;',
            'use Exception;',
            'class FooException extends Exception',
            'public function report(): bool',
            'return false;',
        ], 'app/Exceptions/FooException.php');

        $this->assertFileNotContains([
            'public function render(',
        ], 'app/Exceptions/FooException.php');
    }

    public function testItCanGenerateExceptionFileWithRenderOption(): void
    {
        $this->artisan('make:exception', ['name' => 'FooException', '--render' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Exceptions;',
            'use Exception;',
            'class FooException extends Exception',
            'use Symfony\Component\HttpFoundation\Response;',
            'public function render(Request $request): Response|false',
            'return false;',
        ], 'app/Exceptions/FooException.php');

        $this->assertFileNotContains([
            'public function report()',
        ], 'app/Exceptions/FooException.php');
    }

    public function testItCanGenerateExceptionFileWithReportAndRenderOption(): void
    {
        $this->artisan('make:exception', ['name' => 'FooException', '--report' => true, '--render' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Exceptions;',
            'use Exception;',
            'class FooException extends Exception',
            'use Symfony\Component\HttpFoundation\Response;',
            'public function render(Request $request): Response|false',
            'public function report(): bool',
        ], 'app/Exceptions/FooException.php');
    }
}
