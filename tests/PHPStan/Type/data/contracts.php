<?php

namespace Contracts;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Application as FoundationApplication;

use function PHPStan\Testing\assertType;

function test(Application $app, FoundationApplication $concrete): void
{
    assertType('bool', $app->isLocal());
    assertType('non-empty-string', $app->storagePath('logs'));
    assertType('non-empty-string', $concrete->storagePath('logs'));
}
