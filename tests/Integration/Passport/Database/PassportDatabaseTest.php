<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Passport\Database;

use Hypervel\Database\Migrations\Migration;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\VendorPublishCommand;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Passport\Fixtures\PassportDatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function array_diff;
use function array_map;
use function array_reverse;
use function array_values;
use function basename;
use function glob;
use function sort;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class PassportDatabaseTest extends PassportDatabaseTestCase
{
    public function testPurgingAccessTokensPreservesReplayEvidence(): void
    {
        $client = (string) Str::uuid7();
        DB::table('oauth_clients')->insert([
            'id' => $client, 'name' => 'App', 'secret' => null, 'revoked' => false,
            'grant_types' => '["authorization_code"]', 'redirect_uris' => '[]',
        ]);
        $token = Str::random(80);
        DB::table('oauth_access_tokens')->insert([
            'id' => $token, 'client_id' => $client, 'revoked' => false,
            'user_id' => 1, 'provider' => 'users', 'expires_at' => '2040-01-01 00:00:00',
        ]);
        $family = (string) Str::uuid7();
        DB::table('oauth_refresh_token_families')->insert(['id' => $family]);
        DB::table('oauth_refresh_tokens')->insert([
            'id' => Str::random(80), 'family_id' => $family,
            'access_token_id' => $token, 'revoked' => true,
        ]);
        DB::table('oauth_access_tokens')->where('id', $token)->delete();
        $this->assertSame(1, DB::table('oauth_refresh_tokens')->count());
    }

    public function testRollbackRemovesAllPassportTables(): void
    {
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
        $this->migrations = [];

        foreach ([
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_clients',
            'oauth_refresh_token_families',
            'oauth_signing_keys',
            'oauth_device_codes',
            'oauth_consents',
            'oauth_pushed_authorization_requests',
        ] as $table) {
            $this->assertFalse(Schema::hasTable($table), "Table [{$table}] was not rolled back.");
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPublishedMigrationsRunWithDateRewritingOnAndOff(bool $rewriteDates): void
    {
        // Roll back the pre-migrated fixture tables so we exercise the published files from scratch.
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
        $this->migrations = [];

        $files = new Filesystem;
        $directory = database_path('migrations');
        $files->ensureDirectoryExists($directory);
        $before = glob($directory . '/*.php') ?: [];

        if (! $rewriteDates) {
            VendorPublishCommand::dontUpdateMigrationDates();
        }

        try {
            $this->artisan('vendor:publish', ['--tag' => 'passport-migrations'])->assertSuccessful();

            $after = glob($directory . '/*.php') ?: [];
            $published = array_values(array_diff($after, $before));
            sort($published);
            $this->assertCount(9, $published);

            if (! $rewriteDates) {
                $this->assertContains('2016_06_01_000001_create_oauth_auth_codes_table.php', array_map(basename(...), $published));
            } else {
                $this->assertNotContains('2016_06_01_000001_create_oauth_auth_codes_table.php', array_map(basename(...), $published));
            }

            foreach ($published as $path) {
                /** @var Migration $migration */
                $migration = require $path;
                $migration->up();
                $this->migrations[] = $migration;
            }

            $this->assertTrue(Schema::hasColumns('oauth_clients', ['owner_type', 'owner_id']));
            $this->assertTrue(Schema::hasColumns('oauth_access_tokens', ['user_id', 'provider', 'client_id']));
            $this->assertTrue(Schema::hasColumns('oauth_refresh_tokens', ['access_token_id', 'family_id']));
        } finally {
            foreach (array_diff(glob($directory . '/*.php') ?: [], $before) as $created) {
                $files->delete($created);
            }
        }
    }
}
