<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\ResourceCollection;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use PHPUnit\Framework\Attributes\TestWith;

class ResourceMakeCommandTest extends TestCase
{
    protected array $files = [
        'app/Http/Resources/FooResource.php',
        'app/Http/Resources/FooResourceCollection.php',
        'app/Http/Resources/Foos.php',
    ];

    public function testItCanGenerateResourceFile(): void
    {
        $this->artisan('make:resource', ['name' => 'FooResource'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Resources;',
            'use Hypervel\Http\Resources\Json\JsonResource;',
            'class FooResource extends JsonResource',
            'throw new \LogicException(',
        ], 'app/Http/Resources/FooResource.php');
    }

    public function testItCanGenerateResourceCollectionFile(): void
    {
        $this->artisan('make:resource', ['name' => 'FooResource'])->assertSuccessful();
        require $this->app->path('Http/Resources/FooResource.php');

        $this->artisan('make:resource', ['name' => 'FooResource', '--collects' => 'FooResource', '--force' => true])
            ->assertExitCode(1)->assertOutputContains('Expected an existing JSON item resource');
        $this->assertFileContains(['class FooResource extends JsonResource'], 'app/Http/Resources/FooResource.php');

        $this->artisan('make:resource', ['name' => 'Foos', '--collects' => 'FooResource'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Resources;',
            'use Hypervel\Http\Resources\Json\ResourceCollection;',
            'class Foos extends ResourceCollection',
            'public ?string $collects = FooResource::class;',
        ], 'app/Http/Resources/Foos.php');
        $this->assertFileNotContains(['use App\Http\Resources\FooResource;'], 'app/Http/Resources/Foos.php');
    }

    #[TestWith([Request::class, 'Expected an existing JSON item resource'])]
    #[TestWith([ResourceCollection::class, 'Expected an existing JSON item resource'])]
    #[TestWith([JsonApiResource::class, '::collection()'])]
    public function testCollectionRejectsInvalidItemTypes(string $item, string $message): void
    {
        $this->artisan('make:resource', ['name' => 'Foos', '--collects' => $item])
            ->assertExitCode(1)->assertOutputContains($message);
        $this->assertFilenameNotExists('app/Http/Resources/Foos.php');
    }

    public function testCollectionRequiresAnExplicitItemResource(): void
    {
        $this->artisan('make:resource', ['name' => 'FooResourceCollection'])
            ->assertExitCode(1)->assertOutputContains('--collects=UserResource');
        $this->artisan('make:resource', ['name' => 'FooResource', '--collects' => ''])
            ->assertExitCode(1)->assertOutputContains('The --collects option requires a value.');
        $this->assertFilenameNotExists('app/Http/Resources/FooResourceCollection.php');
        $this->assertFilenameNotExists('app/Http/Resources/FooResource.php');
    }

    public function testItCanGenerateJsonApiResourceFile(): void
    {
        $this->artisan('make:resource', ['name' => 'Foos', '--json-api' => true, '--collects' => 'FooResource'])
            ->assertExitCode(1)->assertOutputContains('collection()');
        $this->assertFilenameNotExists('app/Http/Resources/Foos.php');

        $this->artisan('make:resource', ['name' => 'FooResource', '--json-api' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Resources;',
            'use Hypervel\Http\Resources\JsonApi\JsonApiResource;',
            'class FooResource extends JsonApiResource',
            'public array $attributes = [];',
        ], 'app/Http/Resources/FooResource.php');

        $this->assertFileNotContains([
            'use Hypervel\Http\Request;',
        ], 'app/Http/Resources/FooResource.php');
    }
}
