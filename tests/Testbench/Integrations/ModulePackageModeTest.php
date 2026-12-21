<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Integrations;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Modules\Module;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

use function dirname;
use function Hypervel\Support\php_binary;
use function json_encode;

/**
 * Verifies that an extracted hypervel-module tested as the root package in Testbench package
 * mode automatically loads its config, views, Blade components, translations, migrations,
 * console commands, event listeners, and routes.
 */
class ModulePackageModeTest extends TestCase
{
    private Filesystem $filesystem;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('TestbenchModulePackageMode');
        $this->filesystem->deleteDirectory($this->tempDir);
        $this->filesystem->ensureDirectoryExists($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    #[Test]
    public function itLoadsConventionsAndRoutesForAHypervelModuleRootPackage(): void
    {
        $repoRoot = dirname(__DIR__, 3);
        $packageRoot = $this->tempDir . '/extracted-blog';

        foreach ([
            'config',
            'database/migrations',
            'lang/en',
            'resources/views/components',
            'routes',
            'src/Console/Commands',
            'src/Events',
            'src/Listeners',
            'src/Providers',
            'tests',
            'vendor/composer',
            'vendor/phpunit/phpunit',
        ] as $directory) {
            $this->filesystem->ensureDirectoryExists("{$packageRoot}/{$directory}");
        }

        $this->filesystem->put("{$packageRoot}/vendor/composer/installed.json", '{"packages": []}');
        $this->filesystem->put("{$packageRoot}/vendor/phpunit/phpunit/phpunit", "#!/usr/bin/env php\n<?php\nrequire '{$repoRoot}/vendor/phpunit/phpunit/phpunit';\n");
        chmod("{$packageRoot}/vendor/phpunit/phpunit/phpunit", 0755);

        $this->filesystem->put("{$packageRoot}/composer.json", json_encode([
            'name' => 'acme/extracted-blog',
            'type' => Module::PACKAGE_TYPE,
            'autoload' => [
                'psr-4' => [
                    'Acme\ExtractedBlog\\' => 'src/',
                ],
            ],
            'autoload-dev' => [
                'psr-4' => [
                    'Acme\ExtractedBlog\Tests\\' => 'tests/',
                ],
            ],
            'extra' => [
                'hypervel' => [
                    'providers' => [
                        'Acme\ExtractedBlog\Providers\BlogEventServiceProvider',
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->filesystem->put("{$packageRoot}/config/extracted-blog.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'title' => 'Extracted Blog',
            ];
            PHP);

        $this->filesystem->put("{$packageRoot}/lang/en/messages.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'greeting' => 'Hello from extracted blog',
            ];
            PHP);

        $this->filesystem->put("{$packageRoot}/resources/views/components/banner.blade.php", '<div class="banner">{{ $slot }}</div>');
        $this->filesystem->put("{$packageRoot}/resources/views/show.blade.php", '<x-extracted-blog::banner>{{ __("extracted-blog::messages.greeting") }}</x-extracted-blog::banner>');

        $this->filesystem->put("{$packageRoot}/database/migrations/2026_01_01_000000_create_extracted_posts_table.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Database\Migrations\Migration;
            use Hypervel\Database\Schema\Blueprint;
            use Hypervel\Support\Facades\Schema;

            return new class extends Migration {
                public function up(): void
                {
                    Schema::create('extracted_posts', function (Blueprint $table) {
                        $table->id();
                        $table->string('title');
                    });
                }

                public function down(): void
                {
                    Schema::dropIfExists('extracted_posts');
                }
            };
            PHP);

        $this->filesystem->put("{$packageRoot}/src/Console/Commands/PingBlogCommand.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Console\Commands;

            use Hypervel\Console\Command;

            class PingBlogCommand extends Command
            {
                protected ?string $signature = 'extracted-blog:ping';

                public function handle(): void
                {
                    $this->line('pong');
                }
            }
            PHP);

        $this->filesystem->put("{$packageRoot}/src/Events/ArticlePublished.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Events;

            class ArticlePublished
            {
                public function __construct(public readonly string $title)
                {
                }
            }
            PHP);

        $this->filesystem->put("{$packageRoot}/src/Listeners/RecordPublishedArticle.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Listeners;

            use Acme\ExtractedBlog\Events\ArticlePublished;

            class RecordPublishedArticle
            {
                public static array $recorded = [];

                public function handle(ArticlePublished $event): void
                {
                    self::$recorded[] = $event->title;
                }
            }
            PHP);

        $this->filesystem->put("{$packageRoot}/src/Providers/BlogEventServiceProvider.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Providers;

            use Hypervel\Foundation\Support\Providers\EventServiceProvider;

            class BlogEventServiceProvider extends EventServiceProvider
            {
            }
            PHP);

        $this->filesystem->put("{$packageRoot}/routes/web.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Support\Facades\Route;

            Route::get('/extracted-blog', static fn (): string => (string) view('extracted-blog::show')->render());
            PHP);

        $this->filesystem->put("{$packageRoot}/routes/api.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Support\Facades\Route;

            Route::get('/extracted-blog/status', static fn (): array => ['title' => config('extracted-blog.title')]);
            PHP);

        $this->filesystem->put("{$packageRoot}/tests/bootstrap.php", <<<PHP
            <?php

            declare(strict_types=1);

            \$loader = require '{$repoRoot}/vendor/autoload.php';
            \$loader->addPsr4('Acme\\\\ExtractedBlog\\\\', __DIR__ . '/../src/');
            \$loader->addPsr4('Acme\\\\ExtractedBlog\\\\Tests\\\\', __DIR__ . '/');
            PHP);

        $this->filesystem->put("{$packageRoot}/phpunit.xml", <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit bootstrap="tests/bootstrap.php" colors="false">
                <testsuites>
                    <testsuite name="ExtractedBlog">
                        <directory>tests</directory>
                    </testsuite>
                </testsuites>
                <extensions>
                    <bootstrap class="Hypervel\Testing\PHPUnit\AfterEachTestExtension" />
                </extensions>
                <php>
                    <env name="APP_ENV" value="testing"/>
                    <env name="DB_CONNECTION" value="sqlite"/>
                    <env name="DB_DATABASE" value=":memory:"/>
                </php>
            </phpunit>
            XML);

        $this->filesystem->put("{$packageRoot}/tests/ExtractedBlogTest.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Tests;

            use Acme\ExtractedBlog\Events\ArticlePublished;
            use Acme\ExtractedBlog\Listeners\RecordPublishedArticle;
            use Hypervel\Foundation\PackageManifest;
            use Hypervel\Foundation\Testing\RefreshDatabase;
            use Hypervel\Support\Facades\Event;
            use Hypervel\Support\Facades\Modules;
            use Hypervel\Support\Facades\Schema;
            use Hypervel\Testbench\TestCase;

            class ExtractedBlogTest extends TestCase
            {
                use RefreshDatabase;

                protected bool $enablesPackageDiscoveries = true;

                public function testModuleConventionsAndRoutesLoadInPackageMode(): void
                {
                    $this->assertTrue(Modules::has('extracted-blog'));
                    $this->assertSame([], $this->app->make(PackageManifest::class)->outdatedModules());
                    $this->assertSame('Extracted Blog', config('extracted-blog.title'));
                    $this->assertSame('Hello from extracted blog', __('extracted-blog::messages.greeting'));
                    $this->assertTrue(Schema::hasTable('extracted_posts'));

                    $this->artisan('extracted-blog:ping')
                        ->expectsOutput('pong')
                        ->assertSuccessful();

                    RecordPublishedArticle::$recorded = [];
                    Event::dispatch(new ArticlePublished('Launch'));
                    $this->assertSame(['Launch'], RecordPublishedArticle::$recorded);

                    $this->get('/extracted-blog')
                        ->assertOk()
                        ->assertSee('<div class="banner">Hello from extracted blog</div>', false);

                    $this->get('/api/extracted-blog/status')
                        ->assertOk()
                        ->assertExactJson(['title' => 'Extracted Blog']);
                }
            }
            PHP);

        $this->filesystem->put("{$packageRoot}/tests/WithoutDiscoveryTest.php", <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Acme\ExtractedBlog\Tests;

            use Hypervel\Foundation\Support\Providers\EventServiceProvider;
            use Hypervel\Support\Facades\Modules;
            use Hypervel\Testbench\TestCase;

            class WithoutDiscoveryTest extends TestCase
            {
                public function testModuleAndEventProviderStayAbsentWithoutPackageDiscovery(): void
                {
                    $this->assertFalse(Modules::has('extracted-blog'));
                    $this->assertSame([], $this->app->getProviders(EventServiceProvider::class));
                }
            }
            PHP);

        $process = new Process(
            command: [php_binary(), "{$repoRoot}/src/testbench/bin/testbench", 'package:test', '--no-progress'],
            cwd: $packageRoot,
            env: [
                'TESTBENCH_WORKING_PATH' => $packageRoot,
                'TESTBENCH_BASE_PATH' => false,
                'TESTBENCH_DISCOVERS_ROOT_PACKAGE' => false,
                'TESTBENCH_PACKAGE_TESTER' => false,
                'HYPERVEL_AUTOLOAD_PATH' => "{$packageRoot}/tests/bootstrap.php",
            ],
            timeout: 120,
        );
        $process->run();

        $this->assertTrue(
            $process->isSuccessful(),
            "package:test failed:\nSTDOUT:\n{$process->getOutput()}\nSTDERR:\n{$process->getErrorOutput()}"
        );
        $this->assertStringContainsString('OK (2 tests,', $process->getOutput());
    }
}
