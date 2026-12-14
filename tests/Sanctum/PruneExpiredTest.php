<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Sanctum\Console\Commands\PruneExpired;
use Hypervel\Sanctum\PersonalAccessToken;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_chunk;
use function hash;

class PruneExpiredTest extends TestCase
{
    use RefreshDatabase;

    protected bool $migrateRefresh = true;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            SanctumServiceProvider::class,
        ];
    }

    protected function migrateFreshUsing(): array
    {
        return [
            '--seed' => $this->shouldSeed(),
            '--database' => $this->getRefreshConnection(),
            '--realpath' => true,
            '--path' => [__DIR__ . '/../../src/sanctum/database/migrations'],
        ];
    }

    public function testCommandCanBeResolvedFromCompleteCommandMap(): void
    {
        $command = $this->app->make(Kernel::class)->all()['sanctum:prune-expired'];

        $this->assertInstanceOf(PruneExpired::class, $command);
        $this->assertSame('24', $command->getDefinition()->getOption('hours')->getDefault());
    }

    public function testCanDeleteExpiredTokensWithIntegerExpiration(): void
    {
        $this->app->make('config')
            ->set(['sanctum.expiration' => 60]);

        // Create tokens with different expiration times
        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_1',
            'token' => hash('sha256', 'test_1'),
            'created_at' => CarbonImmutable::now()->subMinutes(181),
        ]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_2',
            'token' => hash('sha256', 'test_2'),
            'created_at' => CarbonImmutable::now()->subMinutes(179),
        ]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_3',
            'token' => hash('sha256', 'test_3'),
            'created_at' => CarbonImmutable::now()->subMinutes(121),
        ]);

        $this->artisan('sanctum:prune-expired --hours=2')
            ->expectsOutputToContain('Tokens expired for more than [2 hours] pruned successfully.');

        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Test_1']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Test_2']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Test_3']);
    }

    public function testCantDeleteExpiredTokensWithNullExpiration(): void
    {
        $this->app->make('config')
            ->set(['sanctum.expiration' => null]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test',
            'token' => hash('sha256', 'test'),
            'created_at' => CarbonImmutable::now()->subMinutes(70),
        ]);

        $this->artisan('sanctum:prune-expired --hours=2')
            ->expectsOutputToContain('Expiration value not specified in configuration file.');

        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Test']);
    }

    public function testInvalidExpirationFailsBeforePruning(): void
    {
        config()->set('sanctum.expiration', '60');
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'Configuration value for key [sanctum.expiration] must be an integer or null, string given.'
        );

        try {
            $this->artisan('sanctum:prune-expired --hours=2');
        } finally {
            $this->assertSame([], DB::getQueryLog());
        }
    }

    public function testCanDeleteExpiredTokensWithExpiresAtExpiration(): void
    {
        $this->app->make('config')
            ->set(['sanctum.expiration' => 60]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_1',
            'token' => hash('sha256', 'test_1'),
            'expires_at' => CarbonImmutable::now()->subMinutes(121),
        ]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_2',
            'token' => hash('sha256', 'test_2'),
            'expires_at' => CarbonImmutable::now()->subMinutes(119),
        ]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Test_3',
            'token' => hash('sha256', 'test_3'),
            'expires_at' => null,
        ]);

        $expired = [];
        for ($i = 0; $i < 1000; ++$i) {
            $expired[] = [
                'tokenable_type' => 'App\Models\User',
                'tokenable_id' => 1,
                'name' => 'expired',
                'token' => hash('sha256', "expired-{$i}"),
                'expires_at' => CarbonImmutable::now()->subDay(),
            ];
        }
        foreach (array_chunk($expired, 100) as $tokens) {
            PersonalAccessToken::insert($tokens);
        }

        $this->artisan('sanctum:prune-expired --hours=2')
            ->expectsOutputToContain('Pruned 1001 expired tokens.')
            ->expectsOutputToContain('Tokens expired for more than [2 hours] pruned successfully.');

        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Test_1']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Test_2']);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Test_3']);
    }

    #[DataProvider('invalidHoursProvider')]
    public function testInvalidHoursFailBeforeQuerying(string $hours): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->artisan("sanctum:prune-expired --hours={$hours}")
            ->expectsOutput('The --hours option must be a non-negative integer.')
            ->assertExitCode(Command::FAILURE);

        $this->assertSame([], DB::getQueryLog());
    }

    public static function invalidHoursProvider(): iterable
    {
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.5'];
        yield 'nonnumeric' => ['invalid'];
    }

    public function testZeroHoursIsAccepted(): void
    {
        $this->app->make('config')->set(['sanctum.expiration' => null]);

        PersonalAccessToken::forceCreate([
            'tokenable_type' => 'App\Models\User',
            'tokenable_id' => 1,
            'name' => 'Expired Now',
            'token' => hash('sha256', 'expired-now'),
            'expires_at' => CarbonImmutable::now()->subSecond(),
        ]);

        $this->artisan('sanctum:prune-expired --hours=0')
            ->assertExitCode(Command::SUCCESS);

        $this->assertDatabaseMissing('personal_access_tokens', ['name' => 'Expired Now']);
    }
}
