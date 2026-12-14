<?php

declare(strict_types=1);

namespace Hypervel\Tests\ClickHouse;

use Generator;
use Hypervel\ClickHouse\Query\SqlLexer;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function array_column;
use function array_map;
use function count;
use function iterator_to_array;
use function strlen;
use function strpos;
use function substr;

class SqlLexerTest extends TestCase
{
    #[DataProvider('quotedAndCommentedSql')]
    public function testPlaceholdersIgnoreQuotedAndCommentedSql(string $prefix): void
    {
        $this->assertSame([
            ['offset' => strlen($prefix), 'length' => 1, 'name' => null, 'type' => null],
        ], iterator_to_array((new SqlLexer)->placeholders($prefix . '?')));
    }

    /**
     * Provide native lexical forms containing non-executable placeholders.
     */
    public static function quotedAndCommentedSql(): iterable
    {
        yield 'single quoted' => ["SELECT '?; {hidden:UInt64}', "];
        yield 'double quoted' => ['SELECT "?; {hidden:UInt64}", '];
        yield 'backtick quoted' => ['SELECT `?; {hidden:UInt64}`, '];
        yield 'doubled single quotes' => ["SELECT 'it''s ?; {hidden:String}', "];
        yield 'doubled double quotes' => ['SELECT "a""?;b", '];
        yield 'doubled backticks' => ['SELECT `a``?;b`, '];
        yield 'escaped single quote' => ["SELECT 'it\\'s ?;', "];
        yield 'escaped double quote' => ['SELECT "a\"?;b", '];
        yield 'escaped backtick' => ['SELECT `a\`?;b`, '];
        yield 'escaped backslash' => ["SELECT '\\\\', "];
        yield 'binary literal' => ["SELECT '\0\xff?;{hidden:String}', "];
        yield 'line comment' => ["SELECT -- ?; {hidden:UInt64}\n"];
        yield 'line comment backslash' => ["SELECT -- ?;\\\n"];
        yield 'line comment carriage return' => ["SELECT -- ignored\r ?;\n"];
        yield 'slash line comment' => ["SELECT // ?; {hidden:UInt64}\n"];
        yield 'hash line comment' => ["SELECT # ?; {hidden:UInt64}\n"];
        yield 'shebang' => ["#! ignored ?;\nSELECT "];
        yield 'block comment' => ['SELECT /* ?; {hidden:UInt64} */ '];
        yield 'nested block comment' => ['SELECT /* outer /* inner */ ?; */ '];
        yield 'quotes inside block comment' => ['SELECT /* \' " ` $$ ?; */ '];
        yield 'empty heredoc tag' => ['SELECT $$ ?; \' " ` {hidden:UInt64} $$, '];
        yield 'named heredoc' => ['SELECT $body_42$ ?; $$ $other$ {hidden:UInt64} $body_42$, '];
        yield 'numeric heredoc tag' => ['SELECT $42$ ?; $42$, '];
        yield 'Unicode string quotes' => ['SELECT ‘?; {hidden:UInt64}’, '];
        yield 'Unicode identifier quotes' => ['SELECT “?; {hidden:UInt64}”, '];
    }

    public function testPositionalScanMatchesTheTokenStreamAndHonorsOverrides(): void
    {
        $sql = "SELECT ? - 1, ? / 2, '2026-01-01', '/api/?', `a``?`, \"b?\" FROM events WHERE id = ?";
        $lexer = new class extends SqlLexer {
            public int $calls = 0;

            /**
             * Count passes through the full lexer.
             */
            protected function tokens(string $sql): Generator
            {
                ++$this->calls;

                return parent::tokens($sql);
            }
        };

        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));
        $this->assertSame([7, 14, strlen($sql) - 1], array_column($placeholders, 'offset'));
        $this->assertSame($placeholders, iterator_to_array($lexer->placeholders($sql)));
        $this->assertSame(1, $lexer->calls);
    }

    public function testMixedPlaceholdersPreserveOrderAndExactNativeSpans(): void
    {
        $native = '{ pair : Tuple(`a}`, String, nested Array(UInt64)) }';
        $sql = 'SELECT ?,' . $native . ',{id:UInt64},{id:UInt64},??';
        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));

        $this->assertSame(['?', $native, '{id:UInt64}', '{id:UInt64}', '?', '?'], array_map(
            static fn (array $placeholder): string => substr($sql, $placeholder['offset'], $placeholder['length']),
            $placeholders,
        ));
        $this->assertSame([null, 'pair', 'id', 'id', null, null], array_column($placeholders, 'name'));
        $this->assertSame([null, 'Tuple(`a}`, String, nested Array(UInt64))', 'UInt64', 'UInt64', null, null], array_column($placeholders, 'type'));
    }

    public function testNativeDeclarationsAreNotValidatedByTheLexer(): void
    {
        $sql = 'SELECT {value:UnknownFutureType(?)}, {value:}, {value:String}';
        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));

        $this->assertSame(['value', 'value', 'value'], array_column($placeholders, 'name'));
        $this->assertSame(['UnknownFutureType(?)', '', 'String'], array_column($placeholders, 'type'));
    }

    public function testNativeHeaderCommentsAndQuotedTypePunctuationKeepTheirSpans(): void
    {
        $sql = "SELECT { /* name */ value /* colon */ : Enum8('};?' = 1, 'it''s}' = 2) }";
        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));

        $this->assertSame([
            [
                'offset' => 7,
                'length' => strlen($sql) - 7,
                'name' => 'value',
                'type' => "Enum8('};?' = 1, 'it''s}' = 2)",
            ],
        ], $placeholders);
    }

    public function testDollarSignsInsideWordsDoNotStartHeredocs(): void
    {
        $sql = 'SELECT column$tag$, ?, other$tag$, {$name:UInt64}';
        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));

        $this->assertSame([null, '$name'], array_column($placeholders, 'name'));
        $this->assertSame(strpos($sql, '?'), $placeholders[0]['offset']);
    }

    public function testHashWithoutSpaceOrShebangDoesNotHideSql(): void
    {
        $this->assertCount(3, iterator_to_array((new SqlLexer)->placeholders("#text ? #\t? #?")));
    }

    public function testNonParameterBracesDoNotHideFollowingBindings(): void
    {
        $sql = "SELECT {'name': ?, 'nested': {id:UInt64}}, {}, {not_a_parameter}, ?";
        $placeholders = iterator_to_array((new SqlLexer)->placeholders($sql));

        $this->assertSame([null, 'id', null], array_column($placeholders, 'name'));
    }

    #[DataProvider('statementLists')]
    public function testStatementSplittingPreservesSqlContents(string $sql, array $expected): void
    {
        $this->assertSame($expected, iterator_to_array((new SqlLexer)->statements($sql)));
    }

    /**
     * Provide statement boundaries and comment-only fragments.
     */
    public static function statementLists(): iterable
    {
        yield 'empty' => ['', []];
        yield 'trivia only' => [" \t\r\n /* comment */ -- trailing", []];
        yield 'empty statements' => ['; /* comment */ ; ;', []];
        yield 'unterminated final statement' => [' SELECT 1; SELECT 2 ', ['SELECT 1', 'SELECT 2']];
        yield 'trailing comment' => ['SELECT 1; // no final statement', ['SELECT 1']];
        yield 'comments retained' => ["-- first\nSELECT 1 /* tail */;\n# second\nSELECT 2", ["-- first\nSELECT 1 /* tail */", "# second\nSELECT 2"]];
        yield 'quoted separators' => ["SELECT ';', \";\", `;`; SELECT 'it''s; fine'", ["SELECT ';', \";\", `;`", "SELECT 'it''s; fine'"]];
        yield 'nested comment' => ['SELECT 1 /* ; /* ; */ ; */; SELECT 2', ['SELECT 1 /* ; /* ; */ ; */', 'SELECT 2']];
        yield 'heredoc' => ['SELECT $body$ ; ? {value:UInt64} $body$; SELECT 2', ['SELECT $body$ ; ? {value:UInt64} $body$', 'SELECT 2']];
        yield 'stored view parameter' => ['CREATE VIEW v AS SELECT {value:UInt64}; SELECT * FROM v(value=42)', ['CREATE VIEW v AS SELECT {value:UInt64}', 'SELECT * FROM v(value=42)']];
        yield 'quoted statement' => ["'only a literal';", ["'only a literal'"]];
    }

    #[DataProvider('unterminatedTokens')]
    public function testUnterminatedTokensFailWithoutExposingSqlContents(string $sql): void
    {
        foreach (['placeholders', 'statements'] as $method) {
            try {
                iterator_to_array((new SqlLexer)->{$method}($sql));
                $this->fail('Expected an unterminated SQL token to fail.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringStartsWith('Unterminated SQL ', $exception->getMessage());
                $this->assertStringNotContainsString('secret', $exception->getMessage());
            }
        }
    }

    /**
     * Provide tokens whose missing terminators make SQL boundaries ambiguous.
     */
    public static function unterminatedTokens(): iterable
    {
        yield ["SELECT 'secret"];
        yield ['SELECT "secret'];
        yield ['SELECT `secret'];
        yield ["SELECT 'secret\\"];
        yield ['SELECT ‘secret'];
        yield ['SELECT “secret'];
        yield ['SELECT /* secret'];
        yield ['SELECT /* outer /* secret */'];
    }

    public function testRandomizedTokenStreamsKeepOnlyCodePositionPlaceholders(): void
    {
        $random = new Randomizer(new Mt19937(42));
        $ignored = array_column(iterator_to_array(self::quotedAndCommentedSql()), 0);
        $lexer = new SqlLexer;

        for ($iteration = 0; $iteration < 100; ++$iteration) {
            $sql = '';
            $expected = [];

            for ($position = 0; $position < 30; ++$position) {
                $sql .= $ignored[$random->getInt(0, count($ignored) - 1)];
                $placeholder = $position % 2 === 0 ? '?' : '{value:Tuple(String, UInt64)}';
                $expected[] = [
                    'offset' => strlen($sql),
                    'length' => strlen($placeholder),
                    'name' => $position % 2 === 0 ? null : 'value',
                    'type' => $position % 2 === 0 ? null : 'Tuple(String, UInt64)',
                ];
                $sql .= $placeholder . ', ';
            }

            $this->assertSame($expected, iterator_to_array($lexer->placeholders($sql)));
        }
    }
}
