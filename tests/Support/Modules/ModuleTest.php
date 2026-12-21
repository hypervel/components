<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\Modules;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Modules\Module;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;

use function realpath;

class ModuleTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $path = ParallelTesting::tempDir('ModuleTest');

        $files = new Filesystem;
        $files->deleteDirectory($path);
        $files->ensureDirectoryExists($path . '/src/Models');
        $files->ensureDirectoryExists($path . '/src/Tests');
        $files->ensureDirectoryExists($path . '/database/factories');

        $this->path = realpath($path);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->path);

        parent::tearDown();
    }

    public function testPaths(): void
    {
        $module = $this->module(['Modules\Blog\\' => ['src/']]);

        $this->assertSame($this->path, $module->path());
        $this->assertSame($this->path . '/routes/web.php', $module->path('routes/web.php'));
        $this->assertSame($this->path . '/src', $module->sourcePath());
        $this->assertSame($this->path . '/src/Listeners', $module->sourcePath('/Listeners'));
    }

    public function testRootNamespaceIsTheShortestPrefix(): void
    {
        $module = $this->module([
            'Modules\Blog\Database\Factories\\' => ['database/factories/'],
            'Modules\Blog\\' => ['src/'],
        ]);

        $this->assertSame('Modules\Blog\\', $module->namespace());
        $this->assertSame($this->path . '/src', $module->sourcePath());
    }

    public function testRootNamespaceIsTheFirstDeclaredOfEquallyShortPrefixes(): void
    {
        $module = $this->module([
            'Modules\Blog\\' => ['src/'],
            'Modules\News\\' => ['database/factories/'],
        ]);

        $this->assertSame('Modules\Blog\\', $module->namespace());
    }

    public function testSourcePathIsTheFirstDirectoryOfTheRootNamespace(): void
    {
        $module = $this->module(['Modules\Blog\\' => ['src/', 'database/factories/']]);

        $this->assertSame($this->path . '/src', $module->sourcePath());
    }

    public function testSourcePathOfADirectoryThatDoesNotExistYet(): void
    {
        $module = $this->module(['Modules\Blog\\' => ['lib/']]);

        $this->assertSame($this->path . '/lib/Models', $module->sourcePath('Models'));
    }

    public function testClassFromFile(): void
    {
        $module = $this->module([
            'Modules\Blog\\' => ['./src', 'database/factories/'],
            'Modules\Blog\Tests\\' => ['src/Tests'],
        ]);

        $this->assertSame('Modules\Blog\Models\Post', $module->classFromFile($this->path . '/src/Models/Post.php'));
        $this->assertSame('Modules\Blog\PostFactory', $module->classFromFile($this->path . '/database/factories/PostFactory.php'));
        $this->assertSame('Modules\Blog\Tests\Feature\PostTest', $module->classFromFile($this->path . '/src/Tests/Feature/PostTest.php'));
        $this->assertNull($module->classFromFile($this->path . '/routes/web.php'));
        $this->assertNull($module->classFromFile($this->path . '/src/Models/.gitkeep'));
        $this->assertNull($module->classFromFile($this->path . '-other/src/Models/Post.php'));
    }

    /**
     * @param array<string, list<string>> $namespaces
     */
    private function module(array $namespaces): Module
    {
        return new Module('blog', 'modules/blog', '1.0.0', $this->path, $namespaces);
    }
}
