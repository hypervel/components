<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MySql;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

// Laravel's counterpart is DatabaseEmulatePreparesMySqlConnectionTest. Hypervel emulates
// prepares by default, so the parent covers that mode and this class covers the other one.
#[RequiresPhpExtension('pdo_mysql')]
class DatabaseNativePreparesMySqlConnectionTest extends DatabaseMySqlConnectionTest
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.mysql.emulate_prepares', false);
        $app->make('config')->set('database.connections.mysql_no_backslash_escapes.emulate_prepares', false);
        $app->make('config')->set('database.connections.mysql_0900_bin.emulate_prepares', false);
    }
}
