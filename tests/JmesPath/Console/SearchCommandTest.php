<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath\Console;

use Hypervel\Console\Command;
use Hypervel\JmesPath\Console\SearchCommand;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\JmesPath;
use Hypervel\Tests\JmesPath\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Tester\CommandTester;

use function str_repeat;

class SearchCommandTest extends TestCase
{
    public function testSearchesStandardInput(): void
    {
        $this->assertSame(
            [Command::SUCCESS, "[\n    1\n]\n", ''],
            $this->search(['expression' => 'orders[?total > `100`].id'], file_get_contents(__DIR__ . '/../Fixtures/orders.json')),
        );
    }

    public function testSearchesAFile(): void
    {
        $this->assertSame(
            [Command::SUCCESS, "50\n", ''],
            $this->search(['expression' => 'orders[1].total', '--file' => __DIR__ . '/../Fixtures/orders.json']),
        );
    }

    public function testWritesResultsWithoutConsoleFormatting(): void
    {
        $this->assertSame(
            [Command::SUCCESS, "\"<info>%s %% é/</info>\"\n", ''],
            $this->search(['expression' => 'note'], '{"note": "<info>%s %% é\/</info>"}'),
        );
    }

    public function testRethrowsWrappedCancellationFromACustomFunction(): void
    {
        $error = new EvaluationException('Interrupted', previous: new CanceledException('Canceled'));
        $this->app->make(JmesPath::class)->extend('interrupt', [], static fn () => throw $error);

        try {
            $this->search(['expression' => 'interrupt()'], '{}');
            $this->fail('Expected cancellation to propagate.');
        } catch (EvaluationException $exception) {
            $this->assertSame($error, $exception);
        }
    }

    public function testKeepsEmptyObjectsUnlessAssociative(): void
    {
        $this->assertSame("{\n    \"a\": {}\n}\n", $this->search(['expression' => '@'], '{"a": {}}')[1]);
        $this->assertSame("{\n    \"a\": []\n}\n", $this->search(['expression' => '@', '--associative' => true], '{"a": {}}')[1]);
    }

    public function testWritesTheParsedExpressionToStandardError(): void
    {
        $this->assertSame(
            [Command::SUCCESS, "1\n", "{\n    \"type\": \"field\",\n    \"value\": \"<a>\"\n}\n"],
            $this->search(['expression' => '"<a>"', '--ast' => true], '{"<a>": 1}'),
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('failureProvider')]
    public function testReportsFailuresOnStandardError(array $input, string $json, string $error): void
    {
        $this->assertSame([Command::FAILURE, '', $error], $this->search($input, $json));
    }

    /**
     * Return failing searches and the error each writes.
     *
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function failureProvider(): iterable
    {
        yield 'malformed JSON' => [['expression' => '@'], '{', "Syntax error\n"];
        yield 'missing file' => [
            ['expression' => '@', '--file' => __DIR__ . '/missing.json'],
            '',
            'File does not exist at path ' . __DIR__ . "/missing.json.\n",
        ];
        yield 'result exceeds encoder depth' => [
            ['expression' => '[[[@]]]'],
            str_repeat('[', 510) . '1' . str_repeat(']', 510),
            "Maximum stack depth exceeded\n",
        ];
        yield 'zero work units' => [['expression' => '@', '--work-units' => '0'], '{}', "The JMESPath expression exceeded its budget of [0] work units.\n"];
        yield 'mixed keys in associative input' => [
            ['expression' => '@', '--associative' => true],
            '{"inner":{"0":2,"name":1}}',
            "This JSON object cannot be represented as an associative array. Run without --associative.\n",
        ];
        yield 'syntax' => [
            ['expression' => 'a || ,b'],
            '{}',
            "Syntax error at character 5\na || ,b\n     ^\nUnexpected \"comma\" token (nud_comma). Expected one of the following tokens: \"identifier\", \"variable\", \"quoted_identifier\", \"current\", \"literal\", \"expref\", \"not\", \"lparen\", \"lbrace\", \"flatten\", \"filter\", \"star\", \"lbracket\"\n",
        ];
        yield 'compilation' => [
            ['expression' => 'missing(a)'],
            '{}',
            "The given expression function [missing] is not supported.\n",
        ];
        yield 'evaluation' => [
            ['expression' => 'floor(a)'],
            '{"a": "x"}',
            "Argument 1 of floor() must be a number; string given.\n",
        ];
        yield 'work units' => [
            ['expression' => 'items[*]', '--work-units' => '10'],
            '{"items": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]}',
            "The JMESPath expression exceeded its budget of [10] work units.\n",
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[TestWith([['--work-units' => '3oops'], 'The --work-units option must be an integer of at least 0.'])]
    #[TestWith([['--work-units' => null], 'The --work-units option must be an integer of at least 0.'])]
    #[TestWith([['--file' => null], 'The --file option requires a value.'])]
    public function testAnOptionWithoutAUsableValueFailsBeforeAnythingIsReadOrWritten(array $options, string $error): void
    {
        [$status, $output, $errorOutput] = $this->search(['expression' => '@', '--ast' => true] + $options, '{');

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame('', $output);
        $this->assertStringContainsString($error, $errorOutput);
        // Neither the parsed expression nor the malformed input's error was reached.
        $this->assertStringNotContainsString('"type"', $errorOutput);
        $this->assertStringNotContainsString('Syntax error', $errorOutput);
    }

    public function testSearchesWithTheConfiguredBudgetWithoutTheOption(): void
    {
        config()->set('jmespath.work_units', 10);

        [$exitCode, , $error] = $this->search(
            ['expression' => 'items[*]'],
            '{"items": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]}',
        );

        $this->assertSame(1, $exitCode);
        $this->assertSame("The JMESPath expression exceeded its budget of [10] work units.\n", $error);
    }

    /**
     * Run the command with the given standard input.
     *
     * @param array<string, mixed> $input
     * @return array{int, string, string}
     */
    protected function search(array $input, string $json = ''): array
    {
        $command = $this->app->make(SearchCommand::class);
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs([$json]);
        $status = $tester->execute($input, ['capture_stderr_separately' => true]);

        return [$status, $tester->getDisplay(), $tester->getErrorOutput()];
    }
}
