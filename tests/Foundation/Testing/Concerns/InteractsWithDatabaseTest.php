<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Faker\Generator;
use Hypervel\Console\OutputStyle;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Database\Connection;
use Hypervel\Database\Query\Expression;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Fixtures\User;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use ReflectionClass;

use function array_map;
use function dirname;
use function get_class;
use function str_contains;

class InteractsWithDatabaseTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    protected function migrateFreshUsing(): array
    {
        return [
            '--database' => $this->getRefreshConnection(),
            '--realpath' => true,
            '--path' => dirname(__DIR__, 2) . '/Fixtures/migrations',
        ];
    }

    public function testAssertDatabaseHas(): void
    {
        $user = User::factory()->create();

        $this->assertDatabaseHas('foundation_test_users', [
            'id' => $user->id,
        ]);
    }

    public function testAssertDatabaseMissing(): void
    {
        $this->assertDatabaseMissing('foundation_test_users', [
            'id' => 1,
        ]);
    }

    public function testAssertDatabaseCount(): void
    {
        $this->assertDatabaseCount('foundation_test_users', 0);

        User::factory()->create();

        $this->assertDatabaseCount('foundation_test_users', 1);
    }

    public function testAssertDatabaseEmpty(): void
    {
        $this->assertDatabaseEmpty('foundation_test_users');
    }

    public function testDatabaseAssertionsPreserveAnExplicitZeroNamedConnection(): void
    {
        config()->set('database.connections.0', config('database.connections.testing'));

        $this->assertSame('0', $this->getConnection('0')->getName());
        $this->assertSame('testing', $this->getConnection('')->getName());
    }

    public function testCastAsJsonUsesSpecifiedConnection(): void
    {
        $database = DB::getFacadeRoot();
        $connection = Double::for(Connection::class)->strict();
        $grammar = new SQLiteGrammar($connection);

        $connection->expects('getQueryGrammar')->returns($grammar);
        $connection->expects('raw')->resolves(
            static fn (string $value): Expression => new Expression($value),
        );
        $connection->expects('escape')->resolves(
            static fn (string $value): string => "'{$value}'",
        );

        try {
            DB::shouldReceive('connection')->once()->with('secondary')->andReturn($connection);

            $expression = $this->castAsJson(['foo' => 'bar'], 'secondary');

            $this->assertSame('\'{"foo":"bar"}\'', $expression->getValue($grammar));
        } finally {
            DB::swap($database);
        }
    }

    public function testCastToJsonSqlite(): void
    {
        $grammar = 'SQLite';

        $this->assertEquals(
            <<<'TEXT'
        '["foo","bar"]'
        TEXT,
            $this->castAsJsonUsingGrammar(['foo', 'bar'], $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        '["foo","bar"]'
        TEXT,
            $this->castAsJsonUsingGrammar(collect(['foo', 'bar']), $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        '{"foo":"bar"}'
        TEXT,
            $this->castAsJsonUsingGrammar((object) ['foo' => 'bar'], $grammar)
        );
    }

    public function testCastToJsonPostgres(): void
    {
        $grammar = 'Postgres';

        $this->assertEquals(
            <<<'TEXT'
        '["foo","bar"]'
        TEXT,
            $this->castAsJsonUsingGrammar(['foo', 'bar'], $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        '["foo","bar"]'
        TEXT,
            $this->castAsJsonUsingGrammar(collect(['foo', 'bar']), $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        '{"foo":"bar"}'
        TEXT,
            $this->castAsJsonUsingGrammar((object) ['foo' => 'bar'], $grammar)
        );
    }

    public function testCastToJsonMySql(): void
    {
        $grammar = 'MySql';

        $this->assertEquals(
            <<<'TEXT'
        cast('["foo","bar"]' as json)
        TEXT,
            $this->castAsJsonUsingGrammar(['foo', 'bar'], $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        cast('["foo","bar"]' as json)
        TEXT,
            $this->castAsJsonUsingGrammar(collect(['foo', 'bar']), $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        cast('{"foo":"bar"}' as json)
        TEXT,
            $this->castAsJsonUsingGrammar((object) ['foo' => 'bar'], $grammar)
        );
    }

    public function testCastToJsonMariaDb(): void
    {
        $grammar = 'MariaDb';

        $this->assertEquals(
            <<<'TEXT'
        json_query('["foo","bar"]', '$')
        TEXT,
            $this->castAsJsonUsingGrammar(['foo', 'bar'], $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        json_query('["foo","bar"]', '$')
        TEXT,
            $this->castAsJsonUsingGrammar(collect(['foo', 'bar']), $grammar)
        );

        $this->assertEquals(
            <<<'TEXT'
        json_query('{"foo":"bar"}', '$')
        TEXT,
            $this->castAsJsonUsingGrammar((object) ['foo' => 'bar'], $grammar)
        );
    }

    /**
     * Cast JSON using the given grammar and the driver-neutral escape boundary.
     */
    protected function castAsJsonUsingGrammar(array|object|string $value, string $grammar): string
    {
        $database = DB::getFacadeRoot();
        $connection = Double::for(Connection::class)->strict();
        $grammarClass = 'Hypervel\Database\Query\Grammars\\' . $grammar . 'Grammar';
        $grammar = new $grammarClass($connection);

        $connection->allows('getQueryGrammar')->returns($grammar);
        $connection->allows('raw')->resolves(
            static fn (string $value): Expression => new Expression($value),
        );
        $connection->allows('escape')->resolves(
            static fn (string $value): string => "'{$value}'",
        );

        try {
            DB::shouldReceive('connection')->with(null)->andReturn($connection);

            return $this->castAsJson($value)->getValue($grammar);
        } finally {
            DB::swap($database);
        }
    }

    public function testAssertModelExists(): void
    {
        $user = User::factory()->create();

        $this->assertModelExists($user);
    }

    public function testAssertModelMissing(): void
    {
        $user = User::factory()->create();
        $user->id = 999;

        $this->assertModelMissing($user);
    }

    public function testFactoryUsesConfiguredFakerLocale(): void
    {
        $locale = 'fr_FR';
        $this->app->make('config')
            ->set('app.faker_locale', $locale);

        $factory = User::factory();

        // Use reflection to access the protected $faker property
        $reflectedClass = new ReflectionClass($factory);
        $fakerProperty = $reflectedClass->getProperty('faker');

        // Trigger faker initialization by calling make()
        $factory->make();

        /** @var Generator $faker */
        $faker = $fakerProperty->getValue($factory);
        $providerClasses = array_map(fn ($provider) => get_class($provider), $faker->getProviders());

        $this->assertTrue(
            Collection::make($providerClasses)->contains(fn ($class) => str_contains($class, $locale)),
            "Expected one of the Faker providers to contain the locale '{$locale}', but none did."
        );
    }

    public function testSeedRunsEachSeederWithoutInteraction(): void
    {
        $kernel = Double::for(KernelContract::class)->strict();
        $kernel->expects('call')
            ->with('db:seed', ['--class' => 'FirstSeeder', '--no-interaction' => true], Argument::type(OutputStyle::class))
            ->returns(0);
        $kernel->expects('call')
            ->with('db:seed', ['--class' => 'SecondSeeder', '--no-interaction' => true], Argument::type(OutputStyle::class))
            ->returns(0);

        $this->app->instance(KernelContract::class, $kernel);

        $this->assertSame($this, $this->seed(['FirstSeeder', 'SecondSeeder']));
    }
}
