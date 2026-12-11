<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse;

use Hypervel\ClickHouse\Connection;
use Hypervel\ClickHouse\Facades\ClickHouse;
use Hypervel\ClickHouse\Schema\Blueprint;
use Hypervel\ClickHouse\Schema\DictionaryDefinition;
use Hypervel\ClickHouse\Types\Type;
use Hypervel\Support\Str;

use function array_fill;
use function strtolower;

class DictionaryTest extends TestCase
{
    public function testLookupsDistinguishBoundSourceExpressionsFromLiteralMissingKeyDefaults(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'dictionary_source_' . strtolower(Str::random(16));
        $name = 'dictionary_' . strtolower(Str::random(16));

        try {
            $schema->create($source, function (Blueprint $table): void {
                $table->uint64('id');
                $table->engine('Memory');
            });
            $connection->table($source)->insert(['id' => 1]);
            $schema->createDictionary($name, function (DictionaryDefinition $dictionary) use ($connection, $source): void {
                $dictionary->primaryKey('id', Type::uint64());
                $dictionary->column('value', Type::uint64())->default('18446744073709551615')
                    ->expression('id + ? + {extra:UInt64}', [2, 'extra' => 3]);
                $dictionary->column('other', Type::uint64())->expression('id + {extra:UInt64}', ['extra' => 3]);
                $dictionary->column('precise', Type::float64())->default(1.2345678901234567)->expression('toFloat64(id)');
                $dictionary->column('not_a_number', Type::float64())->default(NAN)->expression('toFloat64(id)');
                $dictionary->column('positive', Type::float64())->default(INF)->expression('toFloat64(id)');
                $dictionary->column('negative', Type::float64())->default(-INF)->expression('toFloat64(id)');
                $dictionary->column('nullable', Type::nullable(Type::uint64()))->default(null)->expression('toNullable(id)');
                $dictionary->column('items', Type::array(Type::uint64()))->default([7, 8])->expression('[id]');
                $dictionary->column('binary', Type::string())->default("a'\\\0\xFF")->expression('toString(id)');
                $dictionary->source($this->source($connection, $source))->layout('HASHED()')->lifetime(0)
                    ->settings(['max_threads' => 2])->comment('native lookup');
            });

            $present = $connection->selectOne("select dictGet(?, 'value', toUInt64(1)) as value, dictGet(?, 'other', toUInt64(1)) as other", [$name, $name], false);
            $this->assertSame('6', $present->value);
            $this->assertSame('4', $present->other);
            $missing = $connection->selectOne(
                "select dictGet(?, 'value', toUInt64(99)) as value, dictGet(?, 'precise', toUInt64(99)) as precise, "
                . "dictGet(?, 'not_a_number', toUInt64(99)) as not_a_number, dictGet(?, 'positive', toUInt64(99)) as positive, "
                . "dictGet(?, 'negative', toUInt64(99)) as negative, dictGet(?, 'nullable', toUInt64(99)) as nullable, "
                . "dictGet(?, 'items', toUInt64(99)) as items, dictGet(?, 'binary', toUInt64(99)) as binary",
                array_fill(0, 8, $name),
                false,
            );
            $this->assertSame('18446744073709551615', $missing->value);
            $this->assertSame(1.2345678901234567, $missing->precise);
            $this->assertNan($missing->not_a_number);
            $this->assertSame(INF, $missing->positive);
            $this->assertSame(-INF, $missing->negative);
            $this->assertNull($missing->nullable);
            $this->assertSame(['7', '8'], $missing->items);
            $this->assertSame("a'\\\0\xFF", $missing->binary);

            $definition = $connection->scalar('select create_table_query from system.tables where database = currentDatabase() and name = ?', [$name], false);
            $this->assertStringContainsString('LIFETIME(MIN 0 MAX 0)', $definition);
            $this->assertStringContainsString('SETTINGS(max_threads = 2)', $definition);
            $this->assertStringContainsString("COMMENT 'native lookup'", $definition);
            $this->assertStringNotContainsString('{extra:', $definition);

            $schema->dropDictionary($name);
            $this->assertSame('0', $connection->scalar('select count() from system.dictionaries where database = currentDatabase() and name = ?', [$name], false));
        } finally {
            try {
                $schema->dropDictionaryIfExists($name);
            } finally {
                $schema->dropIfExists($source);
            }
        }
    }

    public function testComplexKeysFollowAttributeOrderAndReplacementChangesTheLookup(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'dictionary_source_' . strtolower(Str::random(16));
        $name = 'dictionary_' . strtolower(Str::random(16));

        try {
            $schema->create($source, function (Blueprint $table): void {
                $table->string('tenant');
                $table->uint64('id');
                $table->string('label');
                $table->engine('Memory');
            });
            $connection->table($source)->insert([['tenant' => 'acme', 'id' => 1, 'label' => 'first'], ['tenant' => 'other', 'id' => 1, 'label' => 'second']]);

            foreach ([false, true] as $replace) {
                $method = $replace ? 'createOrReplaceDictionary' : 'createDictionary';
                $schema->{$method}($name, function (DictionaryDefinition $dictionary) use ($connection, $source, $replace): void {
                    $tenant = $dictionary->column('tenant', Type::string());
                    $dictionary->primaryKey('id', Type::uint64());
                    $tenant->primary();
                    $dictionary->column('label', Type::string())->default('missing')->expression('concat(label, ?)', [$replace ? '!' : '?']);
                    $dictionary->source($this->source($connection, $source))->layout('COMPLEX_KEY_HASHED()')->lifetime(0);
                });

                $this->assertSame($replace ? 'first!' : 'first?', $connection->scalar("select dictGet(?, 'label', tuple('acme', toUInt64(1)))", [$name], false));
                $this->assertSame($replace ? 'second!' : 'second?', $connection->scalar("select dictGet(?, 'label', tuple('other', toUInt64(1)))", [$name], false));
                $this->assertSame('missing', $connection->scalar("select dictGet(?, 'label', tuple('absent', toUInt64(1)))", [$name], false));
            }
        } finally {
            try {
                $schema->dropDictionaryIfExists($name);
            } finally {
                $schema->dropIfExists($source);
            }
        }
    }

    public function testRangeLookupUsesItsDeclaredBoundsAndRefreshLifetime(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'dictionary_source_' . strtolower(Str::random(16));
        $name = 'dictionary_' . strtolower(Str::random(16));

        try {
            $schema->create($source, function (Blueprint $table): void {
                $table->uint64('id');
                $table->date('start');
                $table->date('end');
                $table->string('label');
                $table->engine('Memory');
            });
            $connection->table($source)->insert([
                ['id' => 1, 'start' => '2026-01-01', 'end' => '2026-06-30', 'label' => 'first'],
                ['id' => 1, 'start' => '2026-07-01', 'end' => '2026-12-31', 'label' => 'second'],
            ]);
            $schema->createDictionary($name, function (DictionaryDefinition $dictionary) use ($connection, $source): void {
                $dictionary->primaryKey('id', Type::uint64());
                $dictionary->column('start', Type::date());
                $dictionary->column('end', Type::date());
                $dictionary->column('label', Type::string())->default('missing');
                $dictionary->source($this->source($connection, $source))->layout('RANGE_HASHED()')
                    ->range('start', 'end')->lifetime(60, 300);
            });

            foreach (['2026-03-01' => 'first', '2026-09-01' => 'second', '2025-01-01' => 'missing'] as $date => $expected) {
                $this->assertSame($expected, $connection->scalar("select dictGet(?, 'label', toUInt64(1), toDate(?))", [$name, $date], false));
            }
        } finally {
            try {
                $schema->dropDictionaryIfExists($name);
            } finally {
                $schema->dropIfExists($source);
            }
        }
    }

    public function testHierarchicalDictionarySupportsBothDirections(): void
    {
        $connection = ClickHouse::connection();
        $schema = $connection->getSchemaBuilder()->withoutCluster()->timeout(30);
        $source = 'dictionary_source_' . strtolower(Str::random(16));
        $name = 'dictionary_' . strtolower(Str::random(16));

        try {
            $schema->create($source, function (Blueprint $table): void {
                $table->uint64('id');
                $table->uint64('parent');
                $table->engine('Memory');
            });
            $connection->table($source)->insert([['id' => 1, 'parent' => 0], ['id' => 2, 'parent' => 1], ['id' => 3, 'parent' => 2]]);
            $schema->createDictionary($name, function (DictionaryDefinition $dictionary) use ($connection, $source): void {
                $dictionary->primaryKey('id', Type::uint64());
                $dictionary->column('parent', Type::uint64())->default(0)->hierarchical()->bidirectional();
                $dictionary->source($this->source($connection, $source))->layout('HASHED()')->lifetime(0);
            });

            $this->assertSame(['3', '2', '1'], $connection->scalar('select dictGetHierarchy(?, toUInt64(3))', [$name], false));
            $this->assertSame(['2'], $connection->scalar('select dictGetChildren(?, toUInt64(1))', [$name], false));
        } finally {
            try {
                $schema->dropDictionaryIfExists($name);
            } finally {
                $schema->dropIfExists($source);
            }
        }
    }

    /**
     * Authenticate dictionary loading explicitly instead of relying on the default user.
     */
    protected function source(Connection $connection, string $table): string
    {
        return 'CLICKHOUSE(DB ' . $connection->escape($connection->getDatabaseName())
            . ' TABLE ' . $connection->escape($table)
            . ' USER ' . $connection->escape($connection->getConfig('username'))
            . ' PASSWORD ' . $connection->escape($connection->getConfig('password')) . ')';
    }
}
