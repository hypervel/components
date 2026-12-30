<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Support\Facades\DB;

use function realpath;

class RefreshCommandTest extends DatabaseTestCase
{
    public function testRefreshWithoutRealpath(): void
    {
        $this->app->setBasePath(__DIR__);

        $options = [
            '--path' => 'Fixtures/',
        ];

        $this->migrateRefreshWith($options);
    }

    public function testRefreshWithRealpath(): void
    {
        $options = [
            '--path' => realpath(__DIR__ . '/Fixtures/'),
            '--realpath' => true,
        ];

        $this->migrateRefreshWith($options);
    }

    private function migrateRefreshWith(array $options): void
    {
        if ($this->app->make('config')->get('database.default') !== 'testing') {
            $this->artisan('db:wipe', ['--drop-views' => true])->assertSuccessful();
        }

        $this->beforeApplicationDestroyed(function () use ($options) {
            $this->artisan('migrate:rollback', $options)->assertSuccessful();
        });

        $this->artisan('migrate:refresh', $options)->assertSuccessful();
        DB::table('members')->insert(['name' => 'foo', 'email' => 'foo@bar', 'password' => 'secret']);
        $this->assertSame(1, DB::table('members')->count());

        $this->artisan('migrate:refresh', $options)->assertSuccessful();
        $this->assertSame(0, DB::table('members')->count());
    }
}
