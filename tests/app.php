<?php

declare(strict_types=1);

use Hypervel\Contracts\Config\Repository;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Auth\User;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\Tenancy\Fixtures\PHPStan\AnalysisServiceProvider;

return static function (string $runtimePath): Application {
    $builder = Application::configure($runtimePath);

    if (! defined('__PHPSTAN_RUNNING__')) {
        return $builder->create();
    }

    $app = $builder->withProviders([TenancyServiceProvider::class, AnalysisServiceProvider::class])
        ->registered(static function (Application $app): void {
            $app->make(Repository::class)->set('auth.providers.users.model', User::class);
        })
        ->create();

    // Register the debug renderer's views for view-string checks.
    $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
        $app->make(Repository::class)->set('app.debug', true);
    });

    return $app;
};
