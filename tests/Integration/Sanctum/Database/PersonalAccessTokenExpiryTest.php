<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Sanctum\Database;

use Carbon\CarbonInterface;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Auth\User;
use Hypervel\Sanctum\HasApiTokens;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

use function array_chunk;
use function array_fill;
use function array_find;
use function hash;
use function in_array;

class PersonalAccessTokenExpiryTest extends DatabaseTestCase
{
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            SanctumServiceProvider::class,
        ];
    }

    public function testTokenExpiryPersistsBeyondTheTimestampRange(): void
    {
        $expiresAt = CarbonImmutable::create(2040, 1, 2, 3, 4, 5, 'UTC');
        $owner = new SanctumExpiryTestUser;

        // The token table has no tokenable foreign key, so an assigned morph key
        // exercises createToken() without requiring an unrelated owner schema.
        $owner->setAttribute($owner->getKeyName(), 1);

        $token = $owner->createToken('Long-lived token', expiresAt: $expiresAt)->accessToken;
        $persistedExpiresAt = $token->refresh()->expires_at;

        $this->assertInstanceOf(CarbonInterface::class, $persistedExpiresAt);
        $this->assertSame($expiresAt->getTimestamp(), $persistedExpiresAt->getTimestamp());
    }

    public function testPruningHonorsJoinedScopesAcrossPages(): void
    {
        if ($this->driver === 'sqlite') {
            Schema::drop('personal_access_tokens');
            DB::statement('create table personal_access_tokens (id integer primary key, tokenable_type text, tokenable_id integer, name text, token text, expires_at datetime) without rowid');
        }

        Schema::create('token_grants', static function (Blueprint $table): void {
            $table->unsignedBigInteger('token_id')->index();
        });

        $now = CarbonImmutable::now();
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('personal_access_tokens')->insert([
                'id' => $id, 'tokenable_type' => 'user', 'tokenable_id' => 1,
                'name' => 'test', 'token' => hash('sha256', (string) $id),
                'expires_at' => $id === 4 ? $now->addDay() : $now->subDays(2),
            ]);
        }

        foreach (array_chunk(array_fill(0, 1000, ['token_id' => 1]), 250) as $grants) {
            DB::table('token_grants')->insert($grants);
        }
        DB::table('token_grants')->insert([['token_id' => 2], ['token_id' => 4]]);

        PersonalAccessToken::addGlobalScope('granted', static fn (Builder $query) => $query->join('token_grants', 'token_grants.token_id', '=', 'personal_access_tokens.id'));

        $this->artisan('sanctum:prune-expired')->expectsOutputToContain('Pruned 2 expired tokens.')->assertSuccessful();
        $this->assertEquals([3, 4], DB::table('personal_access_tokens')->orderBy('id')->pluck('id')->all());
    }

    public function testExpiryIndexUsesAvailableSparseIndexSupport(): void
    {
        $index = array_find(
            Schema::getIndexes('personal_access_tokens'),
            static fn (array $index): bool => $index['name'] === 'personal_access_tokens_expires_at_index',
        );

        $this->assertNotNull($index);
        $this->assertSame(['expires_at'], $index['columns']);
        $this->assertSame(
            in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true),
            $index['partial'],
        );
    }

    /**
     * Get the migration options for the shipped Sanctum schema.
     *
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--seed' => false,
            '--realpath' => true,
            '--path' => [__DIR__ . '/../../../../src/sanctum/database/migrations'],
        ];
    }
}

class SanctumExpiryTestUser extends User
{
    use HasApiTokens;
}
