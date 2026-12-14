<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan;

use Hypervel\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Large;

use function file_put_contents;
use function json_encode;
use function mkdir;

/**
 * The in-process suite boots a package, whose analysis leaves the values packages merge
 * unknown, so an application's own analysis checks how merged package files compose.
 */
#[Large]
class ConfigCompositionTest extends ResultCacheTestCase
{
    protected string $fixture = 'ConfigComposition';

    public function testApplicationAnalysisTypesMergedPackageFiles(): void
    {
        $applicationPath = $this->copyApplication();
        (new Filesystem)->copyDirectory(__DIR__ . '/Fixtures/Config/application', $applicationPath . '/config');

        // Each assertType() call that does not hold is reported.
        $this->assertSame([], $this->diagnostics($this->analyse($applicationPath), 0));
    }

    public function testModuleConfigsComposeWithApplicationOverridesAndAllowEnvOnlyInConfigFiles(): void
    {
        $applicationPath = $this->copyApplication();
        (new Filesystem)->copyDirectory(__DIR__ . '/Fixtures/Config/application', $applicationPath . '/config');

        mkdir($applicationPath . '/vendor/composer', 0777, true);
        mkdir($applicationPath . '/modules/blog/config', 0777, true);
        mkdir($applicationPath . '/modules/blog/src', 0777, true);
        mkdir($applicationPath . '/modules/reports/config', 0777, true);

        file_put_contents($applicationPath . '/modules/blog/config/blog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'title' => 'Blog',
                'per_page' => (int) env('BLOG_PER_PAGE', 15),
                'shared' => 'module',
            ];
            PHP);

        file_put_contents($applicationPath . '/modules/blog/src/ReadsEnv.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ConfigComposition\Blog;

            class ReadsEnv
            {
                public function value(): mixed
                {
                    return env('BLOG_PER_PAGE');
                }
            }
            PHP);

        file_put_contents($applicationPath . '/modules/reports/config/reports.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'format' => 'pdf',
            ];
            PHP);

        file_put_contents($applicationPath . '/config/blog.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'shared' => 'app',
                'extra' => true,
            ];
            PHP);

        file_put_contents($applicationPath . '/app/ModuleConfigSources.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace ConfigComposition;

            use function PHPStan\Testing\assertType;

            function testModules(): void
            {
                assertType("'Blog'", config('blog.title'));
                assertType('int', config('blog.per_page'));
                assertType("'app'", config('blog.shared'));
                assertType('true', config('blog.extra'));
                assertType("'pdf'", config('reports.format'));
            }
            PHP);

        file_put_contents(
            $applicationPath . '/vendor/composer/installed.json',
            json_encode([
                'packages' => [
                    [
                        'name' => 'modules/blog',
                        'type' => 'hypervel-module',
                        'version' => '1.0.0',
                        'install-path' => '../../modules/blog',
                        'dist' => ['type' => 'path'],
                        'require' => [],
                        'autoload' => [
                            'psr-4' => [
                                'ConfigComposition\Blog\\' => 'src/',
                            ],
                        ],
                    ],
                    [
                        'name' => 'modules/reports',
                        'type' => 'hypervel-module',
                        'version' => '1.0.0',
                        'install-path' => '../../modules/reports',
                        'dist' => ['type' => 'path'],
                        'require' => [],
                        'autoload' => [
                            'psr-4' => [
                                'ConfigComposition\Reports\\' => 'src/',
                            ],
                        ],
                    ],
                ],
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        // ProviderSources.php still passes all assertType() checks (proving unknownWrites remains false
        // with ModulesServiceProvider active), ModuleConfigSources.php passes for both enabled and disabled
        // modules, blog's config file allows env(), and blog's source file reports env().
        $process = $this->analyse(
            $applicationPath,
            environment: ['MODULES_DISABLED' => 'reports'],
            paths: [
                $applicationPath . '/modules/blog/config',
                $applicationPath . '/modules/blog/src',
                $applicationPath . '/modules/reports/config',
            ],
        );

        $this->assertSame([
            'ReadsEnv.php:11 hypervel.noEnvCallsOutsideOfConfig',
        ], $this->diagnostics($process, 1));
    }
}
