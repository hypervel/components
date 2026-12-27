<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Database\Migrations\Migrator;

class MigrationServiceProviderTest extends DatabaseTestCase
{
    /**
     * Test that 'migrator' alias and Migrator::class resolve to the same singleton.
     */
    public function testContainerCanBuildMigrator(): void
    {
        $fromString = $this->app->make('migrator');
        $fromClass = $this->app->make(Migrator::class);

        $this->assertSame($fromString, $fromClass);
    }
}
