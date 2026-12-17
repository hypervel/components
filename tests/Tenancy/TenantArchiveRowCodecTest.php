<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\BinaryParameter;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Tenancy\Database\Archive\TenantArchiveRowCodec;
use Hypervel\Tenancy\Database\Archive\TenantArchiveSQLiteNumbers;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_key_first;
use function array_reverse;
use function array_values;
use function bin2hex;
use function fwrite;
use function ini_set;
use function is_resource;
use function rewind;

class TenantArchiveRowCodecTest extends TestCase
{
    /**
     * Fold supported driver spellings into the same portable schema.
     */
    public function testSchemaColumnsArePortableAndCanonical(): void
    {
        $mysql = $this->node('mysql', [
            $this->column('payload', 'json', 'json', true),
            $this->column('id', 'char(36)', 'char'),
            $this->column('active', 'tinyint(1)', 'tinyint'),
            $this->column('amount', 'float', 'float'),
            $this->column('price', 'decimal(10, 2)', 'decimal'),
            $this->column('contents', 'blob', 'blob'),
            $this->column('founded_year', 'year', 'year'),
        ]);
        $sqlite = $this->node('sqlite', [
            $this->column('price', 'numeric', 'numeric'),
            $this->column('contents', 'blob', 'blob'),
            $this->column('active', 'tinyint(1)', 'tinyint'),
            $this->column('payload', 'text', 'text', true),
            $this->column('id', 'varchar', 'varchar'),
            $this->column('amount', 'float', 'float'),
            $this->column('founded_year', 'integer', 'integer'),
        ]);

        $expected = [
            ['name' => 'active', 'kind' => 'boolean', 'nullable' => false],
            ['name' => 'amount', 'kind' => 'float', 'nullable' => false],
            ['name' => 'contents', 'kind' => 'binary', 'nullable' => false],
            ['name' => 'founded_year', 'kind' => 'integer', 'nullable' => false],
            ['name' => 'id', 'kind' => 'string', 'nullable' => false],
            ['name' => 'payload', 'kind' => 'string', 'nullable' => true],
            ['name' => 'price', 'kind' => 'decimal', 'nullable' => false],
        ];

        $this->assertSame($expected, $this->codec()->schemaColumns($mysql));
        $this->assertSame($expected, $this->codec()->schemaColumns($sqlite));
    }

    /**
     * Distinguish a MySQL boolean alias from an ordinary tiny integer.
     */
    public function testTinyIntegerBooleanAliasIsPreserved(): void
    {
        $node = $this->node('mysql', [
            $this->column('flag', 'tinyint(1)', 'tinyint'),
            $this->column('rank', 'tinyint', 'tinyint'),
        ]);

        $this->assertSame([
            ['name' => 'flag', 'kind' => 'boolean', 'nullable' => false],
            ['name' => 'rank', 'kind' => 'integer', 'nullable' => false],
        ], $this->codec()->schemaColumns($node));
    }

    /**
     * Reject SQL types with no settled portable archive representation.
     */
    public function testUnsupportedSchemaTypeFailsLoudly(): void
    {
        $node = $this->node('pgsql', [
            $this->column('location', 'geometry', 'geometry'),
        ]);

        try {
            $this->codec()->schemaColumns($node);

            $this->fail('The unsupported schema type should have thrown.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                '[records.location]',
                $exception->getMessage(),
            );
            $this->assertStringContainsString(
                '[geometry]',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Canonicalize ordinary scalar database values and restore them for insert.
     */
    public function testScalarRowsRoundTripThroughCanonicalValues(): void
    {
        $node = $this->node('mysql', [
            $this->column('active', 'tinyint(1)', 'tinyint'),
            $this->column('count', 'bigint', 'bigint'),
            $this->column('price', 'decimal(20, 4)', 'decimal'),
            $this->column('ratio', 'float', 'float'),
            $this->column('title', 'varchar(255)', 'varchar'),
            $this->column('optional', 'text', 'text', true),
        ]);

        $exported = $this->codec()->export($node, [
            'active' => 1,
            'count' => '+0012',
            'price' => '001.5000',
            'ratio' => 1.25,
            'title' => 'Example',
            'optional' => null,
        ]);

        $this->assertSame([
            'active' => true,
            'count' => '12',
            'optional' => null,
            'price' => '15e-1',
            'ratio' => '125e-2',
            'title' => 'Example',
        ], $exported);
        $this->assertSame($exported, $this->importNode($node, $exported));
    }

    /**
     * Canonicalize a typed column subset through the shared export path.
     */
    public function testTypedColumnSubsetUsesSharedCanonicalization(): void
    {
        $columns = [
            'document' => $this->column(
                'document',
                'json',
                'json',
            ),
            'active' => $this->column(
                'active',
                'tinyint(1)',
                'tinyint',
            ),
        ];

        $this->assertSame([
            'active' => true,
            'document' => '15e-1',
        ], $exported = $this->codec()->exportColumns(
            'sqlite',
            $columns,
            [
                'document' => 1.5,
                'active' => 1,
            ],
            'global reference [currencies.code]',
        ));
        $this->assertSame($exported, $this->codec()->importColumnBindings(
            'sqlite',
            $columns,
            $exported,
            'global reference [currencies.code]',
        ));
        $this->assertTrue($this->codec()->matchesColumns(
            'sqlite',
            $columns,
            $exported,
            $exported,
            'global reference [currencies.code]',
        ));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'global reference [currencies.code].document',
        );

        $this->codec()->exportColumns(
            'sqlite',
            $columns,
            [
                'document' => INF,
                'active' => 1,
            ],
            'global reference [currencies.code]',
        );
    }

    /**
     * Preserve canonical decimal column names across every row boundary.
     */
    public function testCanonicalDecimalColumnNamesRemainValidArrayKeys(): void
    {
        // PHP coerces canonical decimal array keys such as "2024" to integers.
        $columns = [
            '2024' => $this->column('2024', 'integer', 'integer'),
        ];
        $row = ['2024' => '7'];
        $codec = $this->codec();

        $this->assertSame(2024, array_key_first($columns));
        $exported = $codec->exportColumns(
            'sqlite',
            $columns,
            $row,
            'records',
        );

        $this->assertSame($row, $exported);
        $this->assertSame($row, $codec->importColumnBindings(
            'sqlite',
            $columns,
            $exported,
            'records',
        ));
        $this->assertTrue($codec->matchesColumns(
            'sqlite',
            $columns,
            $row,
            $exported,
            'records',
        ));
        $identity = $codec->columnsIdentity(
            'sqlite',
            $columns,
            $row,
            'records',
        );

        $this->assertStringContainsString('s:4:"2024"', $identity);
    }

    /**
     * Report missing canonical decimal columns through each boundary's exception.
     */
    public function testCanonicalDecimalColumnNamesPreserveMissingColumnDiagnostics(): void
    {
        $columns = [
            '2024' => $this->column('2024', 'integer', 'integer'),
        ];
        $codec = $this->codec();

        try {
            $codec->exportColumns('sqlite', $columns, [], 'records');
            $this->fail('The missing database column was accepted.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                'missing column [2024]',
                $exception->getMessage(),
            );
        }

        try {
            $codec->importColumnBindings('sqlite', $columns, [], 'records');
            $this->fail('The missing archive column was accepted.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                'missing column [2024]',
                $exception->getMessage(),
            );
        }

        try {
            $codec->columnsIdentity('sqlite', $columns, [], 'records');
            $this->fail('The missing identity column was accepted.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                'missing identity column [2024]',
                $exception->getMessage(),
            );
        }
    }

    /**
     * Build portable-key identities with destination string semantics.
     */
    public function testPortableKeyIdentityIsCollisionFreeAndSemantic(): void
    {
        $node = $this->node('pgsql', [
            $this->column('id', 'uuid', 'uuid'),
        ]);
        $codec = $this->codec();

        $canonical = $codec->portableKeyIdentity($node, [
            'id' => '019bfcc3-92e4-7c23-9838-8356799d5297',
        ]);

        $this->assertSame($canonical, $codec->portableKeyIdentity(
            $node,
            ['id' => '{019BFCC392E47C2398388356799D5297}'],
        ));
        $this->assertNotSame($canonical, $codec->portableKeyIdentity(
            $node,
            ['id' => '019bfcc3-92e4-7c23-9838-8356799d5298'],
        ));
    }

    /**
     * Build stable subset identities independently of declaration order.
     */
    public function testColumnIdentityIsCanonicalAndSemantic(): void
    {
        $codec = $this->codec();
        $columns = [
            'uuid' => $this->column('uuid', 'uuid', 'uuid'),
            'enabled' => $this->column(
                'enabled',
                'boolean',
                'boolean',
            ),
            'position' => $this->column(
                'position',
                'integer',
                'integer',
            ),
        ];
        $canonical = $codec->columnsIdentity(
            'pgsql',
            $columns,
            [
                'uuid' => '019bfcc3-92e4-7c23-9838-8356799d5297',
                'enabled' => true,
                'position' => '2',
            ],
            'global reference [catalog]',
        );

        $this->assertSame($canonical, $codec->columnsIdentity(
            'pgsql',
            array_reverse($columns, preserve_keys: true),
            [
                'position' => '2',
                'enabled' => true,
                'uuid' => '{019BFCC392E47C2398388356799D5297}',
            ],
            'global reference [catalog]',
        ));
        $this->assertNotSame($canonical, $codec->columnsIdentity(
            'pgsql',
            $columns,
            [
                'uuid' => '019bfcc3-92e4-7c23-9838-8356799d5297',
                'enabled' => false,
                'position' => '2',
            ],
            'global reference [catalog]',
        ));
    }

    /**
     * Reject native JSON from stable-column identities.
     */
    public function testColumnIdentityRejectsStructuralJson(): void
    {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('uses JSON');

        $this->codec()->columnsIdentity(
            'pgsql',
            ['document' => $this->column('document', 'jsonb', 'jsonb')],
            ['document' => '{"a":1}'],
            'global reference [catalog]',
        );
    }

    /**
     * Reject portable kinds that cannot form stable lookup identities.
     */
    #[DataProvider('unstableIdentityKindProvider')]
    public function testColumnIdentityRejectsUnstableKinds(
        string $type,
        string $typeName,
        mixed $value,
    ): void {
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('unsupported portable kind');

        $this->codec()->columnsIdentity(
            'pgsql',
            ['value' => $this->column('value', $type, $typeName)],
            ['value' => $value],
            'global reference [catalog]',
        );
    }

    /**
     * Provide unstable identity-column kinds.
     *
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function unstableIdentityKindProvider(): iterable
    {
        yield 'decimal' => ['numeric', 'numeric', '1'];
        yield 'float' => ['double precision', 'float8', '1'];
        yield 'binary' => [
            'bytea',
            'bytea',
            ['__hypervel_binary' => ['version' => 1, 'base64' => 'QQ==']],
        ];
    }

    /**
     * Describe a typed column subset through the shared portable schema path.
     */
    public function testTypedColumnSubsetUsesSharedPortableSchema(): void
    {
        $columns = [
            'optional' => $this->column(
                'optional',
                'text',
                'text',
                true,
            ),
            'active' => $this->column(
                'active',
                'tinyint(1)',
                'tinyint',
            ),
        ];

        $this->assertSame([
            ['name' => 'active', 'kind' => 'boolean', 'nullable' => false],
            ['name' => 'optional', 'kind' => 'string', 'nullable' => true],
        ], $this->codec()->schemaColumnsFor(
            'mysql',
            $columns,
            'global reference [currencies.code]',
        ));

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'global reference [currencies.code].location',
        );

        $this->codec()->schemaColumnsFor(
            'pgsql',
            [
                'location' => $this->column(
                    'location',
                    'geometry',
                    'geometry',
                ),
            ],
            'global reference [currencies.code]',
        );
    }

    /**
     * Reject missing and unknown source fields.
     */
    public function testExportRequiresTheExactDatabaseRowShape(): void
    {
        $node = $this->node('sqlite', [
            $this->column('id', 'varchar', 'varchar'),
        ]);

        try {
            $this->codec()->export($node, []);
            $this->fail('Missing source fields were accepted.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                'missing column [id]',
                $exception->getMessage(),
            );
        }

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('unknown column [extra]');

        $this->codec()->export($node, [
            'id' => 'one',
            'extra' => 'two',
        ]);
    }

    /**
     * Reject missing and unknown archive fields.
     */
    public function testImportRequiresTheExactArchiveRowShape(): void
    {
        $node = $this->node('sqlite', [
            $this->column('id', 'varchar', 'varchar'),
        ]);

        try {
            $this->importNode($node, []);
            $this->fail('Missing archive fields were accepted.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                'missing column [id]',
                $exception->getMessage(),
            );
        }

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('unknown column [extra]');

        $this->importNode($node, [
            'id' => 'one',
            'extra' => 'two',
        ]);
    }

    /**
     * Preserve nullable SQL values and reject null for required columns.
     */
    public function testNullabilityIsEnforcedAtTheArchiveBoundary(): void
    {
        $node = $this->node('sqlite', [
            $this->column('required', 'text', 'text'),
            $this->column('optional', 'text', 'text', true),
        ]);

        try {
            $this->importNode($node, [
                'required' => null,
                'optional' => null,
            ]);
            $this->fail('A null required field was accepted.');
        } catch (TenantImportException $exception) {
            $this->assertStringContainsString(
                '[records.required]',
                $exception->getMessage(),
            );
        }

        $this->assertSame([
            'optional' => null,
            'required' => 'value',
        ], $this->importNode($node, [
            'required' => 'value',
            'optional' => null,
        ]));
    }

    /**
     * Encode binary streams, close them, and decode the versioned wrapper.
     */
    public function testBinaryStreamsRoundTripAndAreClosed(): void
    {
        $stream = fopen('php://temp', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, "\x00binary\xff");
        rewind($stream);

        $node = $this->node('mysql', [
            $this->column('contents', 'blob', 'blob'),
        ]);
        $exported = $this->codec()->export($node, [
            'contents' => $stream,
        ]);

        $this->assertFalse(is_resource($stream));
        $this->assertSame([
            'contents' => [
                '__hypervel_binary' => [
                    'version' => 1,
                    'base64' => 'AGJpbmFyef8=',
                ],
            ],
        ], $exported);
        $this->assertSame(
            ['contents' => "\x00binary\xff"],
            $this->importNode($node, $exported),
        );
    }

    /**
     * Convert PostgreSQL binary values to bound hex input.
     */
    public function testPostgresBinaryImportUsesHexInput(): void
    {
        $node = $this->node('pgsql', [
            $this->column('contents', 'bytea', 'bytea'),
        ]);

        $this->assertSame([
            'contents' => '\x0062696e617279ff',
        ], $this->importNode($node, [
            'contents' => [
                '__hypervel_binary' => [
                    'version' => 1,
                    'base64' => 'AGJpbmFyef8=',
                ],
            ],
        ]));
    }

    /**
     * Reject malformed binary wrappers.
     */
    public function testMalformedBinaryWrapperIsRejected(): void
    {
        $node = $this->node('mysql', [
            $this->column('contents', 'blob', 'blob'),
        ]);

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('[records.contents]');

        $this->importNode($node, [
            'contents' => [
                '__hypervel_binary' => [
                    'version' => 1,
                    'base64' => 'not base64',
                ],
            ],
        ]);
    }

    /**
     * Preserve raw JSON text and normalize SQLite numeric JSON scalars.
     */
    public function testJsonExportPreservesTextAndNormalizesSQLiteScalars(): void
    {
        $node = $this->node('sqlite', [
            $this->column('document', 'json', 'json'),
            $this->column('number', 'jsonb', 'jsonb'),
        ]);

        $row = $this->codec()->export($node, [
            'document' => '{"b":2,"a":{"__hypervel_binary":{"version":1,"base64":"QQ=="}}}',
            'number' => 1.5,
        ]);

        $this->assertSame(
            '{"b":2,"a":{"__hypervel_binary":{"version":1,"base64":"QQ=="}}}',
            $row['document'],
        );
        $this->assertSame('15e-1', $row['number']);
        $this->assertSame($row, $this->importNode($node, $row));
    }

    /**
     * Reject invalid JSON and non-finite SQLite numeric JSON.
     */
    public function testInvalidJsonValuesAreRejected(): void
    {
        $node = $this->node('sqlite', [
            $this->column('document', 'json', 'json'),
        ]);

        try {
            $this->codec()->export($node, ['document' => '{']);
            $this->fail('Invalid JSON text was accepted.');
        } catch (MisconfigurationException $exception) {
            $this->assertStringContainsString(
                '[records.document]',
                $exception->getMessage(),
            );
        }

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[records.document]');

        $this->codec()->export($node, ['document' => INF]);
    }

    /**
     * Compare native JSON structurally without conflating objects and lists.
     */
    public function testJsonMatchingUsesStructuralSemantics(): void
    {
        $node = $this->node('pgsql', [
            $this->column('document', 'jsonb', 'jsonb'),
        ]);

        $this->assertTrue($this->codec()->matches(
            $node,
            ['document' => '{"a":1,"b":{"c":true}}'],
            ['document' => '{"b":{"c":true},"a":1.0}'],
        ));
        $this->assertFalse($this->codec()->matches(
            $node,
            ['document' => '{"a":[1,2]}'],
            ['document' => '{"a":[2,1]}'],
        ));
        $this->assertFalse($this->codec()->matches(
            $node,
            ['document' => '{"a":{}}'],
            ['document' => '{"a":[]}'],
        ));
    }

    #[DataProvider('jsonNumbers')]
    public function testJsonNumbersMatchDestinationPrecision(string $driver, string $left, string $right, bool $equal): void
    {
        $node = $this->node($driver, [$this->column('document', 'json', 'json')]);

        $this->assertSame($equal, $this->codec()->matches($node, ['document' => $left], ['document' => $right]));
    }

    public static function jsonNumbers(): iterable
    {
        yield 'PostgreSQL integer' => ['pgsql', '9223372036854775808', '9223372036854775809', false];
        yield 'PostgreSQL decimal' => ['pgsql', '1.00000000000000001', '1.00000000000000002', false];
        yield 'MySQL unsigned integer' => ['mysql', '18446744073709551614', '18446744073709551615', false];
        yield 'MySQL double' => ['mysql', '0.1000000000000000001', '0.1', true];
        yield 'equivalent decimal' => ['mysql', '10', '1e1', true];
        yield 'escaped string and number' => ['pgsql', '{"123":"\u0031"}', '{"123":1}', false];
    }

    /**
     * Keep text-fallback JSON comparison exact.
     */
    public function testJsonTextFallbackUsesExactComparison(): void
    {
        $node = $this->node('mariadb', [
            $this->column('document', 'longtext', 'longtext'),
        ]);

        $this->assertFalse($this->codec()->matches(
            $node,
            ['document' => '{"a":1,"b":2}'],
            ['document' => '{"b":2,"a":1}'],
        ));
    }

    /**
     * Match floating values using the destination's physical precision.
     */
    #[DataProvider('floatingStorageProvider')]
    public function testFloatingMatchingUsesDestinationStorage(
        string $driver,
        string $type,
        string $typeName,
        string $expected,
        string $actual,
        bool $matches,
    ): void {
        $node = $this->node($driver, [
            $this->column('value', $type, $typeName),
        ]);

        $this->assertSame(
            $matches,
            $this->codec()->matches(
                $node,
                ['value' => $expected],
                ['value' => $actual],
            ),
        );
    }

    /**
     * Provide destination float-storage cases.
     *
     * @return iterable<string, array{string, string, string, string, string, bool}>
     */
    public static function floatingStorageProvider(): iterable
    {
        yield 'mysql float is binary32' => [
            'mysql', 'float', 'float', '16777217', '16777216', true,
        ];
        yield 'mariadb float is binary32' => [
            'mariadb', 'float', 'float', '16777217', '16777216', true,
        ];
        yield 'sqlite float is binary64' => [
            'sqlite', 'float', 'float', '16777217', '16777216', false,
        ];
        yield 'postgres float4 is binary32' => [
            'pgsql', 'real', 'float4', '16777217', '16777216', true,
        ];
        yield 'postgres float8 is binary64' => [
            'pgsql', 'double precision', 'float8', '16777217', '16777216', false,
        ];
    }

    public function testExportedFloatsKeepTheirPrecisionRegardlessOfPhpSerializationSettings(): void
    {
        $node = $this->node('sqlite', [$this->column('value', 'real', 'real')]);
        $precision = ini_set('serialize_precision', '5');

        try {
            $row = $this->codec()->export($node, ['value' => 8226956836.053617]);
            $this->assertSame('8226956836053617e-6', $row['value']);
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testSqliteArchivePreservesIntegerDigitsAcrossNumericAndJsonColumns(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('create table records (amount numeric, document json)');
        $node = $this->node('sqlite', [
            $this->column('amount', 'numeric', 'numeric'),
            $this->column('document', 'json', 'json'),
        ]);
        $integer = 1234567890123456780;
        $codec = $this->codec();
        $row = $codec->export($node, ['amount' => $integer, 'document' => $integer]);
        $this->assertSame(['amount' => '123456789012345678e1', 'document' => (string) $integer], $row);

        $database->prepare('insert into records values (:amount, :document)')->execute(
            $codec->importColumnBindings($node->driver, $node->columns, $row, $node->table),
        );
        $this->assertSame([$integer, $integer], $database->query('select * from records')->fetch(PDO::FETCH_NUM));
    }

    #[DataProvider('sqliteStorageComparisons')]
    public function testSqliteComparisonUsesTheStoredNumber(string $type, string $expected, string $destinationInput, bool $matches): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec("create table records (value {$type})");
        $pdo->prepare('insert into records values (?)')->execute([$destinationInput]);
        $node = $this->node('sqlite', [$this->column('value', $type, $type)]);
        $codec = $this->codec();
        [$projection] = TenantArchiveSQLiteNumbers::project(
            new SQLiteConnection($pdo),
            $codec,
            $node->columns,
            [['value' => $expected]],
            'records',
        );
        $actual = $codec->export($node, $pdo->query('select value from records')->fetch(PDO::FETCH_ASSOC));
        $this->assertSame($matches, $codec->matches($node, $projection, $actual));
    }

    public static function sqliteStorageComparisons(): iterable
    {
        yield 'adjacent int64 values' => ['numeric', '9223372036854775807', '9223372036854775806', false];
        yield 'integer overflow to REAL' => ['numeric', '9223372036854775809', '9223372036854775808', true];
        yield 'decimal rounds to one' => ['decimal', '10000000000000001e-16', '1', true];
        yield 'SQLite real parser' => ['real', '8226956836053617e-6', '8226956836053617e-6', true];
        yield 'neighboring doubles' => ['real', '10000000000000002e-16', '1.0000000000000004', false];
        yield 'padded top-level JSON number' => ['json', " 0.1000000000000000001\n", '0.1', true];
        yield 'unrounded nested JSON number' => ['jsonb', '[0.1000000000000000001]', '[0.1]', false];
        yield 'JSON integer after the binary64 boundary' => ['json', '9007199254740993', '9007199254740992', false];
        yield 'JSON decimal stored as an integer' => ['json', '9007199254740993.0', '9007199254740992', true];
        yield 'int64 minimum in both storage classes' => ['jsonb', '-9223372036854775808.0', '-9223372036854775808', true];
    }

    public function testPostgresNumericKeepsAdjacentLargeIntegersDistinct(): void
    {
        $postgres = $this->node('pgsql', [$this->column('value', 'numeric', 'numeric')]);
        $this->assertFalse($this->codec()->matches(
            $postgres,
            ['value' => '9223372036854775809'],
            ['value' => '9223372036854775808'],
        ));
    }

    /**
     * Reject non-finite relational numeric values.
     */
    public function testNonFiniteRelationalNumbersAreRejected(): void
    {
        $node = $this->node('sqlite', [
            $this->column('value', 'float', 'float'),
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('[records.value]');

        $this->codec()->export($node, ['value' => NAN]);
    }

    /**
     * Compare native semantic string values and identities.
     */
    public function testNativeSemanticStringTypesCompareByValue(): void
    {
        $node = $this->node('pgsql', [
            $this->column('uuid_value', 'uuid', 'uuid'),
            $this->column('mac_value', 'macaddr', 'macaddr'),
            $this->column('inet_value', 'inet', 'inet'),
        ]);

        $this->assertTrue($this->codec()->matches($node, [
            'uuid_value' => '{550E8400-E29B-41D4-A716-446655440000}',
            'mac_value' => '08-00-2B-01-02-03',
            'inet_value' => '192.168.001.010',
        ], [
            'uuid_value' => '550e8400e29b41d4a716446655440000',
            'mac_value' => '0800.2b01.0203',
            'inet_value' => '192.168.1.10/32',
        ]));
        $this->assertFalse($this->codec()->matches($node, [
            'uuid_value' => '550e8400-e29b-41d4-a716-446655440000',
            'mac_value' => '08:00:2b:01:02:03',
            'inet_value' => '192.168.1.10/24',
        ], [
            'uuid_value' => '550e8400-e29b-41d4-a716-446655440000',
            'mac_value' => '08:00:2b:01:02:03',
            'inet_value' => '192.168.1.10/32',
        ]));

        $uuid = [
            'uuid_value' => $this->column(
                'uuid_value',
                'uuid',
                'uuid',
            ),
        ];
        $uppercase = [
            'uuid_value' => '550E8400-E29B-41D4-A716-446655440000',
        ];
        $lowercase = [
            'uuid_value' => '550e8400-e29b-41d4-a716-446655440000',
        ];
        $mariaDb = $this->node('mariadb', array_values($uuid));
        $sqlite = $this->node('sqlite', array_values($uuid));

        $this->assertTrue($this->codec()->matches(
            $mariaDb,
            $uppercase,
            $lowercase,
        ));
        $this->assertSame(
            $this->codec()->columnsIdentity(
                'mariadb',
                $uuid,
                $uppercase,
                'records',
            ),
            $this->codec()->columnsIdentity(
                'mariadb',
                $uuid,
                $lowercase,
                'records',
            ),
        );
        $this->assertFalse($this->codec()->matches(
            $sqlite,
            $uppercase,
            $lowercase,
        ));
        $this->assertNotSame(
            $this->codec()->columnsIdentity(
                'sqlite',
                $uuid,
                $uppercase,
                'records',
            ),
            $this->codec()->columnsIdentity(
                'sqlite',
                $uuid,
                $lowercase,
                'records',
            ),
        );
    }

    /**
     * Fall back to exact comparison for malformed semantic strings.
     */
    public function testMalformedSemanticStringsFallBackToExactComparison(): void
    {
        $node = $this->node('pgsql', [
            $this->column('uuid_value', 'uuid', 'uuid'),
        ]);

        $this->assertTrue($this->codec()->matches(
            $node,
            ['uuid_value' => 'not-a-uuid'],
            ['uuid_value' => 'not-a-uuid'],
        ));
        $this->assertFalse($this->codec()->matches(
            $node,
            ['uuid_value' => 'not-a-uuid'],
            ['uuid_value' => 'NOT-A-UUID'],
        ));
    }

    /**
     * Require equal, known row projections for matching.
     */
    public function testMatchesRejectsIncoherentProjections(): void
    {
        $node = $this->node('sqlite', [
            $this->column('id', 'varchar', 'varchar'),
        ]);

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('same known columns');

        $this->codec()->matches(
            $node,
            ['id' => 'one'],
            ['extra' => 'one'],
        );
    }

    /**
     * Wrap only non-null SQLite binary values in BinaryParameter for SQL bindings.
     */
    public function testImportColumnBindingsWrapsOnlyNonNullSqliteBinaryValues(): void
    {
        $columns = [
            'id' => $this->column('id', 'varchar', 'varchar'),
            'payload' => $this->column('payload', 'blob', 'blob'),
            'optional_payload' => $this->column('optional_payload', 'blob', 'blob', nullable: true),
        ];
        $rawBytes = "\x00\x01\x7f\x80\xff";
        $archive = [
            'id' => 'rec-1',
            'payload' => $this->codec()->encodeBinary($rawBytes),
            'optional_payload' => null,
        ];

        $sqliteBindings = $this->codec()->importColumnBindings('sqlite', $columns, $archive, 'records');
        $this->assertSame('rec-1', $sqliteBindings['id']);
        $this->assertInstanceOf(BinaryParameter::class, $sqliteBindings['payload']);
        $this->assertSame($rawBytes, $sqliteBindings['payload']->value);
        $this->assertNull($sqliteBindings['optional_payload']);

        $mysqlBindings = $this->codec()->importColumnBindings('mysql', $columns, $archive, 'records');
        $this->assertSame($rawBytes, $mysqlBindings['payload']);
        $this->assertNull($mysqlBindings['optional_payload']);

        $pgsqlColumns = [
            'id' => $this->column('id', 'varchar', 'varchar'),
            'payload' => $this->column('payload', 'bytea', 'bytea'),
            'optional_payload' => $this->column('optional_payload', 'bytea', 'bytea', nullable: true),
        ];
        $pgsqlBindings = $this->codec()->importColumnBindings('pgsql', $pgsqlColumns, $archive, 'records');
        $this->assertSame('\x' . bin2hex($rawBytes), $pgsqlBindings['payload']);
        $this->assertNull($pgsqlBindings['optional_payload']);
    }

    /**
     * Import one full node row as SQL bindings.
     *
     * @param array<string, mixed> $archiveRow
     * @return array<string, mixed>
     */
    protected function importNode(TenantTableNode $node, array $archiveRow): array
    {
        return $this->codec()->importColumnBindings(
            $node->driver,
            $node->columns,
            $archiveRow,
            $node->table,
        );
    }

    /**
     * Return a codec instance.
     */
    protected function codec(): TenantArchiveRowCodec
    {
        return new TenantArchiveRowCodec;
    }

    /**
     * Build one canonical graph column.
     *
     * @return array{name: string, type: string, type_name: string, nullable: bool}
     */
    protected function column(
        string $name,
        string $type,
        string $typeName,
        bool $nullable = false,
    ): array {
        return [
            'name' => $name,
            'type' => $type,
            'type_name' => $typeName,
            'nullable' => $nullable,
        ];
    }

    /**
     * Build one table node.
     *
     * @param list<array{name: string, type: string, type_name: string, nullable: bool}> $columns
     */
    protected function node(string $driver, array $columns): TenantTableNode
    {
        $columns = array_column($columns, null, 'name');

        return new TenantTableNode(
            driver: $driver,
            table: 'records',
            columns: $columns,
            rlsExempt: false,
            exportExcluded: false,
            portableKey: ['id'],
            transformer: null,
            transformerVersion: null,
            purge: PurgeStrategy::Raw,
            purgeModel: null,
            foreignKeys: [],
            deferredReferences: [],
            globalReferences: [],
            globalMorphs: [],
        );
    }
}
