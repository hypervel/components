<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use function file_put_contents;

class ExceptionMakeCommandTest extends TestCase
{
    protected array $files = [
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
        $this->artisan('make:exception', ['name' => 'FooException'])->assertSuccessful();
        $path = $this->app->basePath('app/Exceptions/FooException.php');
        file_put_contents($path, '<?php // custom exception');

        $this->artisan('make:exception', ['name' => 'App\Exceptions\FooException'])->assertFailed();
        $this->assertSame('<?php // custom exception', file_get_contents($path));
    }

    public function testAnExistingFileIsKeptEvenWhenItsClassCannotBeLoaded(): void
    {
        $this->app->make('files')->put($this->app->basePath('app/Exceptions/FooException.php'), '<?php // work in progress');

        $this->artisan('make:exception', ['name' => 'FooException'])
            ->assertOutputContains('already exists.');

        $this->assertFileContains(['<?php // work in progress'], 'app/Exceptions/FooException.php');
    }
}
