<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\RuntimeInputs;

use Hypervel\Support\ServiceProvider;
use Hypervel\Tests\PHPStan\Fixtures\Bootstrap\AspectGreeter;
use Hypervel\Tests\PHPStan\Fixtures\Bootstrap\GreetingAspect;
use RuntimeInputs\Greeters\FrenchGreeter;
use RuntimeInputs\Greeters\Greeter;

final class ProxiedGreeterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->classMap([AspectGreeter::class => $this->app->basePath('AspectGreeter.php')]);
        $this->aspects(GreetingAspect::class);
    }

    public function boot(): void
    {
        if ((new AspectGreeter)->greet('Ada') === 'Bonjour Ada') {
            $this->app->bind(Greeter::class, FrenchGreeter::class);
        }
    }
}
