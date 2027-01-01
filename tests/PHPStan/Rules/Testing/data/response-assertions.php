<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Foundation\Configuration\Exceptions;
use Hypervel\Foundation\Testing\TestCase;
use Hypervel\Http\Client\Response;
use Hypervel\Inertia\Testing\AssertableInertia;
use Hypervel\Mail\Mailable;
use Hypervel\Telescope\Telescope;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponse;
use Hypervel\Testing\TestView;

function checkResponse(TestResponse $response, TestView $view, Response $client): void
{
    $response->assertSessionHasAll(['status']);
    $response->assertViewHasAll(['user']);
    $view->assertViewHasAll(['user']);
    $response->collect('data');
    $client->collect('data');
    $response->decodeResponseJson();
}

function checkMail(Mailable $mail): void
{
    $mail->assertHasTo('user@example.org');
}

function checkRequests(TestCase $test): void
{
    $test->disableCookieEncryption();
    $test->followingRedirects();
}

function checkFluent(AssertableJson $json, AssertableInertia $page): void
{
    $json->hasAll(['status']);
    $page->missingAll(['error']);
    $json->whereAll(['id' => 1]);
    $json->whereAllType(['id' => 'integer']);
}

function checkSensitiveFields(Exceptions $exceptions): void
{
    $exceptions->dontFlash(['token']);
    Telescope::hideRequestHeaders(['X-Secret']);
    Telescope::hideRequestParameters(['token']);
    Telescope::hideResponseParameters(['token']);
    $exceptions->dontTruncateRequestExceptions();
}

function checkHttpExceptions(Response $response): void
{
    $response->truncateExceptionsAt(10);
    \Hypervel\Support\Facades\Http::dontTruncateExceptions();
    \Hypervel\Http\Client\RequestException::truncate();
}

function checkValidation(TestResponse $response): void
{
    $response->assertSessionHasErrorsIn('profile', 'name');
    $response->assertJsonValidationErrorFor('email');
    $response->assertValid();
    $response->assertInvalid('email');
    $response->assertOnlyInvalid('email');
}

abstract class PackageTest extends TestCase
{
    use \Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;

    public function checkHelpers(TestResponse $response): void
    {
        $this->handleExceptions([]);
        $this->handleValidationExceptions();
        $this->assertDoesntThrow(fn () => null);
        $this->assertFileDoesNotContains(['a'], 'file');
        $this->assertFilenameDoesNotExists('file');
        $this->assertMigrationFileDoesNotContains(['a'], 'file');
        $this->assertMigrationFileDoesNotExists('file');
        $this->swap('service', new \stdClass);
        $response->assertRedirectBackWithErrors();
        $response->assertRedirectBackWithoutErrors();
    }
}

abstract class Field extends \Hypervel\View\Component
{
    public function checkViews(): void
    {
        $this->factory()->shared('errors');
        $this->resolveView();
        self::ignoredParameterNames();
    }

    public function checkCompiler(\Hypervel\View\Compilers\BladeCompiler $compiler): void
    {
        $compiler->setPath('example');
        \Hypervel\Support\Facades\Blade::sanitizeComponentAttribute('example');
        \Hypervel\Support\Facades\Blade::compileEndOnce();
        $compiler->forgetCompiledPath('example');
        \Hypervel\Support\Facades\View::hasRenderedOnce('example');
        \Hypervel\Support\Facades\View::getFragment('example');
        $compiler->getComponentTagCompiler()->compileTags('<x-example />');
        $compiler->getComponentTagCompiler()->compileSlots('<x-slot>Body</x-slot>');
    }
}
