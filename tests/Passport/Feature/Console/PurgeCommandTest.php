<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature\Console;

use Hypervel\Console\Command;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Passport;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Passport\Feature\PassportTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function hash;
use function sprintf;

class PurgeCommandTest extends PassportTestCase
{
    /**
     * Run the lazy migrations before entering dry-run mode.
     */
    protected function setUpInCoroutine(): void
    {
        DB::select('select 1');
    }

    public function testItCanPurgeTokens(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 8));

        $query = DB::pretend(function () {
            $this->artisan('passport:purge')
                ->assertOutputContains('Purged revoked items and items expired for more than 1 week.');
        });

        $this->assertSame([
            'select "oauth_access_tokens"."id" from "oauth_access_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and not exists (select * from "oauth_refresh_tokens" where ("oauth_access_tokens"."id" = "oauth_refresh_tokens"."access_token_id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_auth_codes"."id" from "oauth_auth_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_tokens"."id" from "oauth_refresh_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and not exists (select * from "oauth_access_tokens" where ("oauth_refresh_tokens"."access_token_id" = "oauth_access_tokens"."id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_token_families"."id" from "oauth_refresh_token_families" where not exists (select * from "oauth_refresh_tokens" where "oauth_refresh_token_families"."id" = "oauth_refresh_tokens"."family_id") and "id" is not null order by "id" asc limit 1000',
            'select "oauth_device_codes"."id" from "oauth_device_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "id" is not null order by "id" asc limit 1000',
            'select "oauth_pushed_authorization_requests"."id" from "oauth_pushed_authorization_requests" where "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
        ], array_column($query, 'query'));
    }

    public function testItCanPurgeRevokedTokens(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 8));

        $query = DB::pretend(function () {
            $this->artisan('passport:purge', ['--revoked' => true])
                ->assertOutputContains('Purged revoked items.');
        });

        $this->assertSame([
            'select "oauth_access_tokens"."id" from "oauth_access_tokens" where ("revoked" = 1) and not exists (select * from "oauth_refresh_tokens" where ("oauth_access_tokens"."id" = "oauth_refresh_tokens"."access_token_id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_auth_codes"."id" from "oauth_auth_codes" where ("revoked" = 1) and "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_tokens"."id" from "oauth_refresh_tokens" where ("revoked" = 1) and "expires_at" <= \'2000-01-08 00:00:00\' and not exists (select * from "oauth_access_tokens" where ("oauth_refresh_tokens"."access_token_id" = "oauth_access_tokens"."id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_token_families"."id" from "oauth_refresh_token_families" where not exists (select * from "oauth_refresh_tokens" where "oauth_refresh_token_families"."id" = "oauth_refresh_tokens"."family_id") and "id" is not null order by "id" asc limit 1000',
            'select "oauth_device_codes"."id" from "oauth_device_codes" where ("revoked" = 1) and "id" is not null order by "id" asc limit 1000',
        ], array_column($query, 'query'));
    }

    public function testItCanPurgeExpiredTokens(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 8));

        $query = DB::pretend(function () {
            $this->artisan('passport:purge', ['--expired' => true])
                ->assertOutputContains('Purged items expired for more than 1 week.');
        });

        $this->assertSame([
            'select "oauth_access_tokens"."id" from "oauth_access_tokens" where ("expires_at" < \'2000-01-01 00:00:00\') and not exists (select * from "oauth_refresh_tokens" where ("oauth_access_tokens"."id" = "oauth_refresh_tokens"."access_token_id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_auth_codes"."id" from "oauth_auth_codes" where ("expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_tokens"."id" from "oauth_refresh_tokens" where ("expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and not exists (select * from "oauth_access_tokens" where ("oauth_refresh_tokens"."access_token_id" = "oauth_access_tokens"."id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_token_families"."id" from "oauth_refresh_token_families" where not exists (select * from "oauth_refresh_tokens" where "oauth_refresh_token_families"."id" = "oauth_refresh_tokens"."family_id") and "id" is not null order by "id" asc limit 1000',
            'select "oauth_device_codes"."id" from "oauth_device_codes" where ("expires_at" < \'2000-01-01 00:00:00\') and "id" is not null order by "id" asc limit 1000',
            'select "oauth_pushed_authorization_requests"."id" from "oauth_pushed_authorization_requests" where "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
        ], array_column($query, 'query'));
    }

    public function testItCanPurgeRevokedAndExpiredTokens(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 8));

        $query = DB::pretend(function () {
            $this->artisan('passport:purge', ['--revoked' => true, '--expired' => true])
                ->assertOutputContains('Purged revoked items and items expired for more than 1 week.');
        });

        $this->assertSame([
            'select "oauth_access_tokens"."id" from "oauth_access_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and not exists (select * from "oauth_refresh_tokens" where ("oauth_access_tokens"."id" = "oauth_refresh_tokens"."access_token_id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_auth_codes"."id" from "oauth_auth_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_tokens"."id" from "oauth_refresh_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-08 00:00:00\' and not exists (select * from "oauth_access_tokens" where ("oauth_refresh_tokens"."access_token_id" = "oauth_access_tokens"."id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-08 00:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_token_families"."id" from "oauth_refresh_token_families" where not exists (select * from "oauth_refresh_tokens" where "oauth_refresh_token_families"."id" = "oauth_refresh_tokens"."family_id") and "id" is not null order by "id" asc limit 1000',
            'select "oauth_device_codes"."id" from "oauth_device_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "id" is not null order by "id" asc limit 1000',
            'select "oauth_pushed_authorization_requests"."id" from "oauth_pushed_authorization_requests" where "expires_at" <= \'2000-01-08 00:00:00\' and "id" is not null order by "id" asc limit 1000',
        ], array_column($query, 'query'));
    }

    public function testItCanPurgeTokensByHours(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 1, 2));

        $query = DB::pretend(function () {
            $this->artisan('passport:purge', ['--hours' => 2])
                ->assertOutputContains('Purged revoked items and items expired for more than 2 hours.');
        });

        $this->assertSame([
            'select "oauth_access_tokens"."id" from "oauth_access_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and not exists (select * from "oauth_refresh_tokens" where ("oauth_access_tokens"."id" = "oauth_refresh_tokens"."access_token_id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-01 02:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_auth_codes"."id" from "oauth_auth_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-01 02:00:00\' and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_tokens"."id" from "oauth_refresh_tokens" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "expires_at" <= \'2000-01-01 02:00:00\' and not exists (select * from "oauth_access_tokens" where ("oauth_refresh_tokens"."access_token_id" = "oauth_access_tokens"."id") and ("revoked" = 0 and ("expires_at" is null or "expires_at" > \'2000-01-01 02:00:00\'))) and "id" is not null order by "id" asc limit 1000',
            'select "oauth_refresh_token_families"."id" from "oauth_refresh_token_families" where not exists (select * from "oauth_refresh_tokens" where "oauth_refresh_token_families"."id" = "oauth_refresh_tokens"."family_id") and "id" is not null order by "id" asc limit 1000',
            'select "oauth_device_codes"."id" from "oauth_device_codes" where ("revoked" = 1 or "expires_at" < \'2000-01-01 00:00:00\') and "id" is not null order by "id" asc limit 1000',
            'select "oauth_pushed_authorization_requests"."id" from "oauth_pushed_authorization_requests" where "expires_at" <= \'2000-01-01 02:00:00\' and "id" is not null order by "id" asc limit 1000',
        ], array_column($query, 'query'));
    }

    #[WithConfig('database.connections.credentials', ['driver' => 'sqlite', 'database' => ':memory:'])]
    public function testOnePurgeRemovesTheFamilyEmptiedByItsOwnDeletesDespiteReplicaLag(): void
    {
        $this->artisan('migrate', ['--database' => 'credentials'])->assertSuccessful();
        $family = Passport::refreshTokenFamily()->newQuery()->create();
        $token = Passport::refreshToken()->newQuery()->create([
            'id' => 'expired',
            'access_token_id' => 'expired',
            'family_id' => $family->getKey(),
            'revoked' => true,
            'expires_at' => now()->subDay(),
        ]);

        $writer = DB::connection('credentials');
        $writer->table('oauth_refresh_token_families')->insert($family->getAttributes());
        $writer->table('oauth_refresh_tokens')->insert($token->getAttributes());
        $writer->setReadPdo(DB::connection()->getPdo());
        try {
            DB::usingConnection('credentials', fn () => $this->artisan('passport:purge', ['--revoked' => true])->assertSuccessful());
        } finally {
            $writer->setReadPdo(null);
        }

        $this->assertSame(0, $writer->table('oauth_refresh_tokens')->count());
        $this->assertSame(0, $writer->table('oauth_refresh_token_families')->count());
    }

    public function testPurgeBatchesDeletionsAndPreservesActiveRefreshesAndReuseEvidence(): void
    {
        $this->travelTo(CarbonImmutable::create(2000, 1, 8));
        $client = ClientFactory::new()->create();
        $expired = now()->subWeeks(2);
        $future = now()->addWeek();
        $tokens = [];

        for ($index = 0; $index < 1001; ++$index) {
            $tokens[] = [
                'id' => sprintf('expired-%04d', $index),
                'client_id' => $client->getKey(),
                'revoked' => false,
                'expires_at' => $expired,
            ];
        }

        Passport::token()->newQuery()->insert($tokens);

        foreach (['active', 'refresh-future', 'refresh-indefinite', 'used-refresh', 'expired-refresh'] as $id) {
            Passport::token()->newQuery()->create([
                'id' => $id,
                'client_id' => $client->getKey(),
                'revoked' => $id !== 'active',
                'expires_at' => $future,
            ]);
        }

        $liveFamily = Passport::refreshTokenFamily()->newQuery()->create();
        $expiredFamily = Passport::refreshTokenFamily()->newQuery()->create();
        $emptyFamily = Passport::refreshTokenFamily()->newQuery()->create();

        foreach ([
            ['active', false, $expired, $liveFamily->getKey()],
            ['refresh-future', false, $future, $liveFamily->getKey()],
            ['refresh-indefinite', false, null, $liveFamily->getKey()],
            ['used-refresh', true, $future, $liveFamily->getKey()],
            ['expired-refresh', true, $expired, $expiredFamily->getKey()],
        ] as [$id, $revoked, $expiration, $familyId]) {
            Passport::refreshToken()->newQuery()->create([
                'id' => $id,
                'access_token_id' => $id,
                'family_id' => $familyId,
                'revoked' => $revoked,
                'expires_at' => $expiration,
            ]);
        }

        foreach (['active' => false, 'revoked' => true] as $id => $revoked) {
            Passport::authCode()->newQuery()->create([
                'id' => $id,
                'user_id' => 1,
                'client_id' => $client->getKey(),
                'revoked' => $revoked,
                'expires_at' => $future,
            ]);
            Passport::deviceCode()->newQuery()->create([
                'id' => $id,
                'user_code' => $id,
                'client_id' => $client->getKey(),
                'scopes' => [],
                'revoked' => $revoked,
                'expires_at' => $future,
            ]);
        }

        $this->artisan('passport:purge')->assertSuccessful();

        $this->assertSame(['active', 'refresh-future', 'refresh-indefinite'], Passport::token()->newQuery()->orderBy('id')->pluck('id')->all());
        $this->assertSame(['active', 'refresh-future', 'refresh-indefinite', 'used-refresh'], Passport::refreshToken()->newQuery()->orderBy('id')->pluck('id')->all());
        $this->assertSame([$liveFamily->getKey()], Passport::refreshTokenFamily()->newQuery()->pluck('id')->all());
        $this->assertModelMissing($expiredFamily);
        $this->assertModelMissing($emptyFamily);
        $this->assertEqualsCanonicalizing(['active', 'revoked'], Passport::authCode()->newQuery()->pluck('id')->all());
        $this->assertSame(['active'], Passport::deviceCode()->newQuery()->pluck('id')->all());

        $this->travelTo($future->addWeek()->addSecond());
        $this->artisan('passport:purge')->assertSuccessful();

        $this->assertDatabaseCount('oauth_refresh_tokens', 1);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => 'refresh-indefinite']);
        $this->assertDatabaseCount('oauth_refresh_token_families', 1);
    }

    #[TestWith([[]])]
    #[TestWith([['--expired' => true, '--hours' => 168]])]
    #[TestWith([['--revoked' => true]])]
    public function testPushedRequestsExpireWithoutTheCredentialRetentionDelay(array $options): void
    {
        $this->freezeTime();
        $client = ClientFactory::new()->create();

        foreach (['expired' => now()->subSecond(), 'current' => now()->addMinute()] as $id => $expiry) {
            Passport::pushedAuthorizationRequest()->newQuery()->create([
                'id' => hash('sha256', $id), 'client_id' => $client->id,
                'parameters' => [], 'scopes' => [], 'redirect_uri' => $client->redirect_uris[0], 'expires_at' => $expiry,
            ]);
        }

        $command = $this->artisan('passport:purge', $options);
        if (! isset($options['--revoked'])) {
            $command->assertOutputContains('Purged expired pushed authorization requests.');
        }
        $command->assertSuccessful();
        $this->assertDatabaseHas('oauth_pushed_authorization_requests', ['id' => hash('sha256', 'current')]);
        $this->assertSame(isset($options['--revoked']), Passport::pushedAuthorizationRequest()->newQuery()->whereKey(hash('sha256', 'expired'))->exists());
    }

    #[DataProvider('invalidHours')]
    public function testHoursMustBeANonNegativeInteger(string $hours): void
    {
        $this->artisan('passport:purge', ['--hours' => $hours])
            ->assertOutputContains('The --hours option must be a non-negative integer.')
            ->assertExitCode(Command::FAILURE);
    }

    /**
     * Provide invalid retention periods.
     */
    public static function invalidHours(): array
    {
        return [['-1'], ['1.5'], ['invalid']];
    }
}
