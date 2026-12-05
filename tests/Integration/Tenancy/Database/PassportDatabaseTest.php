<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Database;

use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\PassportDatabaseTestCase;
use PHPUnit\Framework\Attributes\TestWith;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql', 'sqlite'])]
class PassportDatabaseTest extends PassportDatabaseTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testReplacementSchemaPreservesOwnershipAndReplayEvidence(bool $shared): void
    {
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        foreach ([$first, $second] as $index => $id) {
            DB::table('tenants')->insert([
                'id' => $id, 'name' => 'Tenant', 'slug' => 'tenant-' . $index,
                'status' => 'active', 'settings' => '{}',
            ]);
        }
        $client = (string) Str::uuid7();
        DB::table('oauth_clients')->insert([
            'id' => $client, 'name' => 'App', 'secret' => null, 'revoked' => false,
            'grant_types' => '["authorization_code"]', 'redirect_uris' => '[]',
            ...($shared ? [] : ['tenant_id' => $first]),
        ]);
        $token = Str::random(80);
        DB::table('oauth_access_tokens')->insert([
            'id' => $token, 'tenant_id' => $first, 'client_id' => $client, 'revoked' => false,
            'user_id' => (string) Str::uuid7(), 'provider' => 'users', 'expires_at' => '2040-01-01 00:00:00',
        ]);
        $family = (string) Str::uuid7();
        DB::table('oauth_refresh_token_families')->insert(['id' => $family, 'tenant_id' => $first]);
        DB::table('oauth_refresh_tokens')->insert([
            'id' => Str::random(80), 'tenant_id' => $first, 'family_id' => $family,
            'access_token_id' => $token, 'revoked' => true,
        ]);
        DB::table('oauth_access_tokens')->where('id', $token)->delete();
        $this->assertSame(1, DB::table('oauth_refresh_tokens')->count());

        try {
            DB::table('oauth_refresh_tokens')->insert([
                'id' => Str::random(80), 'tenant_id' => $second, 'family_id' => $family,
                'access_token_id' => $token, 'revoked' => false,
            ]);
            $this->fail('A refresh token cannot reference another tenant\'s family.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('oauth_refresh_tokens')->count());
        }

        $attributes = ['id' => Str::random(80), 'tenant_id' => $second, 'client_id' => $client, 'revoked' => false];
        if ($shared) {
            $this->assertTrue(DB::table('oauth_access_tokens')->insert($attributes));
        } else {
            $this->expectException(QueryException::class);
            DB::table('oauth_access_tokens')->insert($attributes);
        }
    }
}
