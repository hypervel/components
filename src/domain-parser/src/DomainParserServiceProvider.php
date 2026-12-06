<?php

declare(strict_types=1);

namespace Hypervel\DomainParser;

use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\DomainParser\Console\UpdateCommand;
use Hypervel\DomainParser\Resources\CurrentPublicSuffixList;
use Hypervel\DomainParser\Resources\CurrentTopLevelDomainList;
use Hypervel\DomainParser\Resources\DomainResources;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\ServiceProvider;
use Pdp\PublicSuffixList;
use Pdp\TopLevelDomainList;

use function dirname;

class DomainParserServiceProvider extends ServiceProvider
{
    /**
     * Register domain-parser services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__) . '/config/domain-parser.php',
            'domain-parser',
        );

        $this->app->singleton(DomainResources::class, function ($app) {
            $config = $app->make(Repository::class);

            return new DomainResources(
                files: $app->make(Filesystem::class),
                exceptions: $app->make(ExceptionHandler::class),
                bundledDirectory: dirname(__DIR__) . '/resources',
                storageDirectory: $app->storagePath(
                    'framework/domain-parser',
                ),
                reloadCheckSeconds: $config->integer(
                    'domain-parser.reload_check_seconds',
                ),
            );
        });

        $this->app->singleton(
            PublicSuffixList::class,
            CurrentPublicSuffixList::class,
        );
        $this->app->singleton(
            TopLevelDomainList::class,
            CurrentTopLevelDomainList::class,
        );
        $this->app->singleton(
            'domain-parser',
            fn ($app) => new DomainParser(
                $app->make(PublicSuffixList::class),
                $app->make(TopLevelDomainList::class),
            ),
        );
        $this->app->alias('domain-parser', DomainParser::class);
    }

    /**
     * Bootstrap domain-parser services.
     */
    public function boot(Repository $config): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([UpdateCommand::class]);
            $this->publishes([
                dirname(__DIR__) . '/config/domain-parser.php' => config_path('domain-parser.php'),
            ], 'domain-parser-config');
        }

        $this->callAfterResolving(
            Schedule::class,
            static function (Schedule $schedule) use ($config): void {
                if ($config->boolean('domain-parser.updates.enabled')) {
                    $schedule->command(UpdateCommand::class)->cron($config->string('domain-parser.updates.schedule'))->runInBackground();
                }
            },
        );
    }
}
