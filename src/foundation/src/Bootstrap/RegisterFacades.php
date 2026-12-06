<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Bootstrap;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Support\Facades\Facade;

class RegisterFacades
{
    /**
     * Set the application used by facades. Hypervel uses explicit imports instead of global aliases or generated real-time facades.
     */
    public function bootstrap(ApplicationContract $app): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }
}
