<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MariaDb;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

// The parent covers emulated prepares, the default connection mode.
#[RequiresPhpExtension('pdo_mysql')]
class DatabaseNativePreparesMariaDbConnectionTest extends DatabaseMariaDbConnectionTest
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.mariadb.emulate_prepares', false);
    }
}
