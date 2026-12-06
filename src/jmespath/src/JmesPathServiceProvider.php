<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Hypervel\JmesPath\Console\SearchCommand;
use Hypervel\Support\ServiceProvider;

use function dirname;

class JmesPathServiceProvider extends ServiceProvider
{
    /**
     * Register the JMESPath services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/jmespath.php', 'jmespath');
    }

    /**
     * Bootstrap the JMESPath services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SearchCommand::class]);
            $this->publishes([
                dirname(__DIR__) . '/config/jmespath.php' => $this->app->configPath('jmespath.php'),
            ], 'jmespath-config');
        }
    }
}
