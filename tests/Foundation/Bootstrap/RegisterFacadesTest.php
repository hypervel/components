<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Bootstrap;

use Hypervel\Config\Repository;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\RegisterFacades;
use Hypervel\Support\Facades\App;
use Hypervel\Tests\TestCase;

use function class_exists;

class RegisterFacadesTest extends TestCase
{
    // REMOVED: Laravel's AliasLoader and real-time facades.
    public function testBootstrapInitializesFacadesWithoutRegisteringGlobalNames(): void
    {
        $app = new Application;
        $app->instance('config', new Repository(['app' => ['aliases' => ['ConfiguredAppAlias' => App::class]]]));

        (new RegisterFacades)->bootstrap($app);

        $this->assertSame($app, App::getFacadeRoot());
        $this->assertFalse(class_exists('ConfiguredAppAlias', false));
    }
}
