<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\Modules;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use function array_keys;
use function json_encode;
use function realpath;
use function str_replace;
use function symlink;
use function ucwords;

class ModuleRegistryTest extends TestCase
{
    private Filesystem $files;

    private string $basePath;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $manifest = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem;

        $basePath = ParallelTesting::tempDir('ModuleRegistryTest');

        $this->files->deleteDirectory($basePath);
        $this->files->ensureDirectoryExists($basePath . '/vendor/composer');

        $this->basePath = realpath($basePath);
    }

    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->basePath);

        parent::tearDown();
    }

    public function testModulesAreBuiltFromTheManifest(): void
    {
        $this->module('shared');
        $this->module('blog', [
            'version' => '1.2.0',
            'require' => ['php' => '^8.4', 'modules/shared' => '*', 'vendor/package' => '^1.0'],
            'require-dev' => ['modules/reports' => '*', 'vendor/testing' => '^1.0'],
            'extra' => ['hypervel' => ['providers' => [ModuleRegistryTestProvider::class]]],
        ]);
        $this->module('reports', install: 'vendor/acme/reports');

        $registry = $this->registry();
        $blog = $registry->find('blog');

        $this->assertSame('blog', $blog->name);
        $this->assertSame('modules/blog', $blog->package);
        $this->assertSame('1.2.0', $blog->version);
        $this->assertSame(['shared'], $blog->requires);
        $this->assertSame(['reports'], $blog->devRequires);
        $this->assertSame([ModuleRegistryTestProvider::class], $blog->providers);
        $this->assertTrue($blog->local);
        $this->assertSame('Modules\Blog\\', $blog->namespace());

        // Local modules are linked into the vendor directory, and paths resolve the link.
        $this->assertSame($this->basePath . '/modules/blog', $blog->path());
        $this->assertSame($this->basePath . '/modules/blog/src', $blog->sourcePath());

        $this->assertFalse($registry->find('reports')->local);
        $this->assertSame($this->basePath . '/vendor/acme/reports', $registry->find('reports')->path());
    }

    public function testFindingModules(): void
    {
        $this->module('blog');
        $this->module('shop');

        $registry = $this->registry(['shop', 'not-installed']);

        $this->assertSame(['blog', 'shop'], array_keys($registry->all()));
        $this->assertSame(['blog'], array_keys($registry->enabled()));
        $this->assertTrue($registry->has('shop'));
        $this->assertFalse($registry->has('news'));
        $this->assertTrue($registry->isEnabled('blog'));
        $this->assertFalse($registry->isEnabled('shop'));
        $this->assertFalse($registry->isEnabled('news'));
        $this->assertSame('shop', $registry->findOrFail('shop')->name);
        $this->assertNull($registry->find('news'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Module [news] is not installed.');

        $registry->findOrFail('news');
    }

    public function testModulesLoadAfterTheModulesTheyRequire(): void
    {
        $this->module('alpha', ['require' => ['modules/zulu' => '*']]);
        $this->module('beta', ['require' => ['modules/alpha' => '*']]);
        $this->module('zulu');

        $this->assertSame(['zulu', 'alpha', 'beta'], array_keys($this->registry()->all()));
    }

    public function testUnrelatedModulesLoadByHighestProviderPriorityThenName(): void
    {
        $this->module('alpha', ['extra' => ['hypervel' => ['providers' => [ModuleRegistryTestLowPriorityProvider::class]]]]);
        $this->module('bravo');
        $this->module('charlie');
        $this->module('delta', ['extra' => ['hypervel' => ['providers' => [
            ModuleRegistryTestProvider::class,
            ModuleRegistryTestHighPriorityProvider::class,
        ]]]]);

        // A module without providers counts as priority zero, so it loads before one whose
        // only provider has a negative priority.
        $this->assertSame(['delta', 'bravo', 'charlie', 'alpha'], array_keys($this->registry()->all()));
    }

    public function testRequirementsWinOverPriority(): void
    {
        $this->module('alpha', [
            'require' => ['modules/bravo' => '*'],
            'extra' => ['hypervel' => ['providers' => [ModuleRegistryTestHighPriorityProvider::class]]],
        ]);
        $this->module('bravo');

        $this->assertSame(['bravo', 'alpha'], array_keys($this->registry()->all()));
    }

    public function testTwoModulesRequiringEachOtherThrow(): void
    {
        $this->module('blog', ['require' => ['modules/billing' => '*']]);
        $this->module('billing', ['require' => ['modules/blog' => '*']]);

        try {
            $this->registry();

            $this->fail('Expected circular module requirements to throw.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('[billing -> blog -> billing]', $exception->getMessage());
            $this->assertStringContainsString('[composer update modules/billing modules/blog]', $exception->getMessage());
        }
    }

    public function testLongerRequirementCycleNamesOnlyTheModulesInTheCycle(): void
    {
        $this->module('alpha', ['require' => ['modules/blog' => '*']]);
        $this->module('blog', ['require' => ['modules/billing' => '*']]);
        $this->module('billing', ['require' => ['modules/shop' => '*']]);
        $this->module('shop', ['require' => ['modules/blog' => '*']]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('[blog -> billing -> shop -> blog]');

        $this->registry();
    }

    public function testEnabledModuleRequiringDisabledModuleThrows(): void
    {
        $this->module('blog');
        $this->module('billing', ['require' => ['modules/blog' => '*']]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The module [billing] requires the module [blog], which is disabled.');

        $this->registry(['blog']);
    }

    public function testDisabledModulesMayRequireDisabledModules(): void
    {
        $this->module('blog');
        $this->module('billing', ['require' => ['modules/blog' => '*']]);
        $this->module('reports', ['require-dev' => ['modules/blog' => '*']]);

        // Reports only needs blog for its tests, so it stays enabled without it.
        $this->assertSame(['reports'], array_keys($this->registry(['blog', 'billing'])->enabled()));
    }

    public function testProvidersOfDisabledModulesAreNotLoaded(): void
    {
        $this->module('blog', ['extra' => ['hypervel' => ['providers' => ['Modules\Blog\Providers\MissingProvider']]]]);

        $this->assertSame(['Modules\Blog\Providers\MissingProvider'], $this->registry(['blog'])->find('blog')->providers);
    }

    public function testDependenciesOf(): void
    {
        $this->module('alpha');
        $this->module('bravo', ['require' => ['modules/alpha' => '*']]);
        $this->module('charlie', ['require' => ['modules/bravo' => '*', 'modules/alpha' => '*']]);
        $this->module('delta', ['require' => ['modules/charlie' => '*'], 'require-dev' => ['modules/echo' => '*']]);
        $this->module('echo');

        $registry = $this->registry();

        $this->assertSame(['alpha', 'bravo', 'charlie'], $registry->dependenciesOf('delta'));
        $this->assertSame([], $registry->dependenciesOf('alpha'));
    }

    public function testForClassMatchesTheLongestPrefix(): void
    {
        $this->module('blog', ['autoload' => ['psr-4' => [
            'Modules\Blog\\' => 'src/',
            'Database\Factories\Blog\\' => 'database/factories/',
        ]]]);
        $this->module('comments', ['autoload' => ['psr-4' => ['Modules\Blog\Comments\\' => 'src/']]]);

        $registry = $this->registry();

        $this->assertSame('blog', $registry->forClass('Modules\Blog\Models\Post')->name);
        $this->assertSame('blog', $registry->forClass('\Modules\Blog\Models\Post')->name);
        $this->assertSame('blog', $registry->forClass('Database\Factories\Blog\PostFactory')->name);
        $this->assertSame('comments', $registry->forClass('Modules\Blog\Comments\Models\Comment')->name);
        $this->assertNull($registry->forClass('Modules\Blogging\Post'));
        $this->assertNull($registry->forClass('App\Models\User'));
        $this->assertNull($registry->forClass('Post'));
    }

    public function testForPathAndClassFromFile(): void
    {
        $this->module('blog');
        $this->module('blog-comments');

        $registry = $this->registry();

        $this->assertSame('blog', $registry->forPath($this->basePath . '/modules/blog')->name);
        $this->assertSame('blog', $registry->forPath($this->basePath . '/modules/blog/routes/web.php')->name);
        $this->assertSame('blog-comments', $registry->forPath($this->basePath . '/modules/blog-comments/src/Comment.php')->name);
        $this->assertNull($registry->forPath($this->basePath . '/app/Models/User.php'));

        $this->assertSame(
            'Modules\BlogComments\Models\Comment',
            $registry->classFromFile($this->basePath . '/modules/blog-comments/src/Models/Comment.php')
        );
        $this->assertNull($registry->classFromFile($this->basePath . '/app/Models/User.php'));
    }

    public function testForPathPrefersTheDeepestContainingModule(): void
    {
        $this->module('alpha', install: 'packages/alpha');
        $this->module('zeta', install: 'packages/alpha/vendor/acme/zeta');

        $registry = $this->registry();

        $this->assertSame(['alpha', 'zeta'], array_keys($registry->all()));
        $this->assertSame('zeta', $registry->forPath($this->basePath . '/packages/alpha/vendor/acme/zeta/src/Item.php')->name);
        $this->assertSame(
            'Modules\Zeta\Item',
            $registry->classFromFile($this->basePath . '/packages/alpha/vendor/acme/zeta/src/Item.php')
        );
    }

    public function testUnknownDisabledListsEachNameThatMatchesNoModuleOnce(): void
    {
        $this->module('blog');
        $this->module('shop');

        $this->assertSame([], $this->registry(['blog'])->unknownDisabled());

        $registry = $this->registry(['Blog', 'shop', 'billng', 'Blog']);

        // A name in the wrong case disables nothing, so it is reported and not matched.
        $this->assertSame(['Blog', 'billng'], $registry->unknownDisabled());
        $this->assertTrue($registry->isEnabled('blog'));
    }

    public function testMissingModuleDirectoryThrows(): void
    {
        $this->module('blog');

        $this->files->deleteDirectory($this->basePath . '/modules/blog');

        try {
            $this->registry();

            $this->fail('The registry was built for a module whose directory is missing.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('module [blog]', $exception->getMessage());
            $this->assertStringContainsString($this->basePath . '/vendor/composer/../modules/blog', $exception->getMessage());
            $this->assertStringContainsString('[composer install]', $exception->getMessage());
            $this->assertStringContainsString('[composer remove modules/blog]', $exception->getMessage());
        }
    }

    /**
     * Install a module. Local modules live in the modules directory and are linked into
     * the vendor directory, as a Composer path repository does.
     *
     * @param array<string, mixed> $composer
     * @param null|string $install the directory to install into instead, relative to the base path
     */
    private function module(string $name, array $composer = [], ?string $install = null): void
    {
        $package = [
            'name' => 'modules/' . $name,
            'type' => 'hypervel-module',
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Modules\\' . str_replace('-', '', ucwords($name, '-')) . '\\' => 'src/']],
            ...$composer,
        ];

        $path = $this->basePath . '/' . ($install ?? 'modules/' . $name);

        $this->files->ensureDirectoryExists($path . '/src');
        $this->files->put($path . '/composer.json', json_encode($package, JSON_THROW_ON_ERROR));

        if ($install === null) {
            $this->files->ensureDirectoryExists($this->basePath . '/vendor/modules');

            symlink('../../modules/' . $name, $this->basePath . '/vendor/modules/' . $name);
        }

        $this->manifest[$package['name']] = [
            ...($package['extra']['hypervel'] ?? []),
            'version' => $package['version'],
            'module' => PackageManifest::moduleMetadata([
                ...$package,
                'install-path' => $install === null ? '../modules/' . $name : '../../' . $install,
                'dist' => ['type' => $install === null ? 'path' : 'zip'],
            ]),
        ];
    }

    /**
     * @param array<int, string> $disabled
     */
    private function registry(array $disabled = []): ModuleRegistry
    {
        return new ModuleRegistry($this->manifest, $this->basePath . '/vendor', $disabled);
    }
}

class ModuleRegistryTestProvider extends ServiceProvider
{
}

class ModuleRegistryTestHighPriorityProvider extends ServiceProvider
{
    public int $priority = 10;
}

class ModuleRegistryTestLowPriorityProvider extends ServiceProvider
{
    public int $priority = -10;
}
