<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Closure;
use Hypervel\ClickHouse\Client\BinaryJsonDecoder;
use Hypervel\ClickHouse\Client\BinaryJsonEncoder;
use Hypervel\ClickHouse\Client\EndpointSelector;
use Hypervel\ClickHouse\Client\RequestCompiler;
use Hypervel\ClickHouse\Client\ValueDecoder;
use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Query\QueryOptions;
use Hypervel\ClickHouse\Query\Result;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\Database\ConfigurationUrlParser;
use Hypervel\Support\Collection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function strtolower;

class SchemaChangeTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('executionTimeouts')]
    public function testSchemaTimeoutReachesPreparationAndDdl(bool $pretend, ?int $timeout): void
    {
        $connection = $this->connection();
        $connection->expects('selectResult')->with(
            'describe table `events`',
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->retryOnConnectionLoss === false),
        )->resolves(function () use ($connection): Result {
            $this->assertFalse($connection->pretending());

            return new Result(new Collection([$this->column('value')]), [], 'snapshot');
        });
        $connection->expects('statementResult')->with(
            'alter table `events` modify column `value` String',
            [],
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->settings['alter_sync'] === 2),
        )->resolves(function () use ($connection, $pretend): Result {
            $this->assertSame($pretend, $connection->pretending());

            return new Result(new Collection, [], 'ddl');
        });
        $schema = $connection->getSchemaBuilder()->timeout(9)->timeout($timeout);
        $change = fn () => $schema->table('events', fn (Blueprint $table) => $table->string('value')->change());

        if ($pretend) {
            $connection->pretend($change);
        } else {
            $change();
        }

        $this->assertFalse($connection->pretending());
    }

    public static function executionTimeouts(): iterable
    {
        yield 'real override' => [false, 7];
        yield 'real reset' => [false, null];
        yield 'pretend override' => [true, 7];
        yield 'pretend reset' => [true, null];
    }

    public function testDirectCompilationTimeoutIsNotRetainedBetweenCalls(): void
    {
        $connection = $this->connection();
        $table = new Blueprint($connection, 'events');
        $table->string('value')->change();

        foreach ([7, null] as $timeout) {
            $connection->expects('selectResult')->with(
                'describe table `events`',
                [],
                false,
                Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === $timeout && $options->retryOnConnectionLoss === false),
            )->returns(new Result(new Collection([$this->column('value')]), [], 'snapshot'));

            $this->assertSame(['alter table `events` modify column `value` String'], $timeout === null ? $table->toSql() : $table->toSql($timeout));
        }
    }

    public function testOmittedExpressionsAreRemovedBeforeASeparateDefinitionAlter(): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('value', 'DEFAULT', 'comment', 'ZSTD(3)', 'at + INTERVAL 1 YEAR')]);
        $table = new Blueprint($connection, 'events');
        $table->string('value')->nullable()->change();

        $this->assertSame([
            'alter table `events` modify column `value` remove default, modify column `value` remove comment, modify column `value` remove codec, modify column `value` remove ttl',
            'alter table `events` modify column `value` Nullable(String)',
        ], $table->toSql());
    }

    public function testNonDefaultModifiersRemainInOneAlterAfterTheDefinition(): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('value', comment: 'old', codec: 'ZSTD(3)', ttl: 'at')]);
        $table = new Blueprint($connection, 'events');
        $table->string('value')->change();

        $this->assertSame([
            'alter table `events` modify column `value` String, modify column `value` remove comment, modify column `value` remove codec, modify column `value` remove ttl',
        ], $table->toSql());
    }

    public function testExplicitReplacementModifiersDoNotNeedSeparateRemovals(): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('value', 'ALIAS', 'old', 'ZSTD(3)', 'at')]);
        $table = new Blueprint($connection, 'events');
        $table->string('value')->default('new')->comment('')->codec('ZSTD(1)')->ttl('at + INTERVAL 1 YEAR')->change();
        $table->string('value')->change();

        $this->assertSame([
            "alter table `events` modify column `value` String default 'new' comment '' codec(ZSTD(1)) ttl at + INTERVAL 1 YEAR",
            'alter table `events` modify column `value` remove default, modify column `value` remove codec, modify column `value` remove ttl',
            'alter table `events` modify column `value` String',
        ], $table->toSql());
    }

    public function testOrderedAddRenameDropChangeAndExplicitRemovalsShareOneSnapshot(): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('old', 'DEFAULT', 'old comment'), $this->column('reused', 'ALIAS', 'stale')]);
        $table = new Blueprint($connection, 'events');
        $table->renameColumn('old', 'renamed');
        $table->removeComment('renamed');
        $table->string('renamed')->change();
        $table->string('added')->default('new');
        $table->string('added')->change();
        $table->dropColumn('reused');
        $table->string('reused');
        $table->string('reused')->nullable()->change();

        $this->assertSame([
            'alter table `events` rename column `old` to `renamed`',
            'alter table `events` modify column `renamed` remove comment',
            'alter table `events` modify column `renamed` remove default',
            'alter table `events` modify column `renamed` String',
            "alter table `events` add column `added` String default 'new'",
            'alter table `events` modify column `added` remove default',
            'alter table `events` modify column `added` String',
            'alter table `events` drop column `reused`',
            'alter table `events` add column `reused` String',
            'alter table `events` modify column `reused` Nullable(String)',
        ], $table->toSql());
    }

    #[DataProvider('generatedModifiers')]
    public function testNullGeneratedModifiersPreserveRestatedDefaultsAndTrackTheirRemoval(string $modifier): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, []);
        $table = new Blueprint($connection, 'events');
        $table->timestamp('occurred_at')->useCurrent()->{$modifier}(null);
        $table->timestamp('occurred_at')->useCurrent()->{$modifier}(null)->change();
        $table->timestamp('occurred_at')->{$modifier}(null)->change();
        $table->timestamp('occurred_at')->{$modifier}(null)->change();

        $this->assertSame([
            'alter table `events` add column `occurred_at` DateTime default now()',
            'alter table `events` modify column `occurred_at` DateTime default now()',
            'alter table `events` modify column `occurred_at` remove default',
            'alter table `events` modify column `occurred_at` DateTime',
            'alter table `events` modify column `occurred_at` DateTime',
        ], $table->toSql());
    }

    #[DataProvider('generatedModifiers')]
    public function testNullGeneratedModifiersRemoveExistingGeneratedExpressions(string $modifier): void
    {
        $kind = $modifier === 'storedAs' ? 'MATERIALIZED' : 'ALIAS';
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('value', $kind)]);
        $table = new Blueprint($connection, 'events');
        $table->string('value')->{$modifier}(null)->change();

        $this->assertSame([
            'alter table `events` modify column `value` remove ' . strtolower($kind),
            'alter table `events` modify column `value` String',
        ], $table->toSql());
    }

    /**
     * Provide inherited generated modifiers.
     */
    public static function generatedModifiers(): iterable
    {
        yield ['storedAs'];
        yield ['virtualAs'];
    }

    public function testRepeatedCompilationReloadsMetadataWithoutRetainingThePreviousSnapshot(): void
    {
        $connection = $this->connection();
        $connection->expects('selectResult')->times(2)->returns(
            new Result(new Collection([$this->column('value', 'DEFAULT')]), [], 'first'),
            new Result(new Collection([$this->column('value')]), [], 'second'),
        );
        $table = new Blueprint($connection, 'events');
        $table->string('value')->change();

        $this->assertSame(['alter table `events` modify column `value` remove default', 'alter table `events` modify column `value` String'], $table->toSql());
        $this->assertSame(['alter table `events` modify column `value` String'], $table->toSql());
    }

    public function testPretendReadsTheQualifiedWriterSnapshotOutsidePretendButDoesNotExecuteDdl(): void
    {
        $connection = $this->connection();
        $connection->setTablePrefix('app_');
        $connection->expects('selectResult')->with(
            'describe table `tenant`.`app_events`',
            [],
            false,
            Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === 7 && $options->retryOnConnectionLoss === false),
        )->resolves(function () use ($connection): Result {
            $this->assertFalse($connection->pretending());

            return new Result(new Collection([$this->column('value')]), [], 'snapshot');
        });
        $logs = $connection->pretend(fn () => $connection->getSchemaBuilder()->timeout(7)->table(
            'tenant.events',
            fn (Blueprint $table) => $table->string('value')->change(),
        ));

        $this->assertSame(['alter table `tenant`.`app_events` modify column `value` String'], array_column($logs, 'query'));
        $this->assertFalse($connection->pretending());
    }

    public function testEphemeralOmissionHasAnActionableErrorWithoutSilentlyRetainingIt(): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('input', 'EPHEMERAL')]);
        $table = new Blueprint($connection, 'events');
        $table->uint64('input')->change();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Explicitly retain ephemeral() or replace it');
        $table->toSql();
    }

    #[DataProvider('ephemeralReplacements')]
    public function testExplicitEphemeralRetentionOrReplacementRemainsAvailable(Closure $define, string $definition): void
    {
        $connection = $this->connection();
        $this->snapshot($connection, [$this->column('input', 'EPHEMERAL')]);
        $table = new Blueprint($connection, 'events');
        $define($table);

        $this->assertSame(['alter table `events` modify column `input` UInt64 ' . $definition], $table->toSql());
    }

    /**
     * Provide explicit native default kinds, including expression-free EPHEMERAL.
     */
    public static function ephemeralReplacements(): iterable
    {
        yield [fn (Blueprint $table) => $table->uint64('input')->ephemeral()->change(), 'ephemeral'];
        yield [fn (Blueprint $table) => $table->uint64('input')->ephemeral('id')->change(), 'ephemeral id'];
        yield [fn (Blueprint $table) => $table->uint64('input')->default(1)->change(), "default CAST('1', 'Int64')"];
        yield [fn (Blueprint $table) => $table->uint64('input')->materialized('id')->change(), 'materialized id'];
        yield [fn (Blueprint $table) => $table->uint64('input')->alias('id')->change(), 'alias id'];
    }

    public function testExplicitRemovalsWithoutChangesDoNotReadMetadataOrHideAbsentPropertyErrors(): void
    {
        $connection = $this->connection();
        $table = new Blueprint($connection, 'events');

        foreach (['Default', 'Materialized', 'Alias', 'Comment', 'Codec', 'Ttl'] as $attribute) {
            $table->{'remove' . $attribute}('value');
        }

        $this->assertSame(array_map(
            static fn (string $attribute): string => 'alter table `events` modify column `value` remove ' . $attribute,
            ['default', 'materialized', 'alias', 'comment', 'codec', 'ttl'],
        ), $table->toSql());
    }

    /**
     * Expect one metadata read through the real native schema builder.
     */
    protected function snapshot(Connection $connection, array $columns): void
    {
        $connection->expects('selectResult')->with('describe table `events`', [], false, Argument::satisfies(static fn (QueryOptions $options): bool => $options->timeout === null && $options->retryOnConnectionLoss === false))
            ->returns(new Result(new Collection($columns), [], 'snapshot'));
    }

    /**
     * Build a native DESCRIBE row for the relevant modifier shape.
     */
    protected function column(string $name, string $defaultKind = '', string $comment = '', string $codec = '', string $ttl = ''): object
    {
        return (object) ['name' => $name, 'type' => 'String', 'default_type' => $defaultKind, 'default_expression' => '', 'comment' => $comment, 'codec_expression' => $codec, 'ttl_expression' => $ttl];
    }

    /**
     * Keep execution and pretend real while replacing only the metadata response.
     */
    protected function connection(): Connection
    {
        $config = ['name' => 'analytics', 'driver' => 'clickhouse', 'database' => 'analytics', 'host' => 'not-opened.invalid', 'username' => 'default', 'password' => ''];
        $connection = Double::for(new Connection(
            $config,
            new EndpointSelector($config, new ConfigurationUrlParser),
            new RequestCompiler(new SqlLexer, new BinaryJsonEncoder),
            new BinaryJsonDecoder,
            new ValueDecoder,
        ))->passthru();
        $connection->useDefaultSchemaGrammar();

        return $connection;
    }
}
