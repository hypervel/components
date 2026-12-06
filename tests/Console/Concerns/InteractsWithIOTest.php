<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Concerns;

use Generator;
use Hypervel\Console\Command;
use Hypervel\Console\Concerns\InteractsWithIO;
use Hypervel\Console\OutputStyle;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;

use function array_keys;
use function array_values;
use function count;

class InteractsWithIOTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('iterableDataProvider')]
    public function testWithProgressBarIterable(array $iterable): void
    {
        $command = new CommandInteractsWithIO;
        $bufferedOutput = new BufferedOutput;
        $command->setOutput(new OutputStyle(new ArgvInput, $bufferedOutput));

        $calledTimes = 0;
        $result = $command->withProgressBar($iterable, function (string $value, ProgressBar $bar, int|string $key) use (&$calledTimes, $iterable): void {
            $this->assertInstanceOf(ProgressBar::class, $bar);
            $this->assertSame(count($iterable), $bar->getMaxSteps());
            $this->assertSame(array_values($iterable)[$calledTimes], $value);
            $this->assertSame(array_keys($iterable)[$calledTimes], $key);
            ++$calledTimes;
        });

        $this->assertSame(count($iterable), $calledTimes);
        $this->assertSame($iterable, $result);
    }

    /**
     * Provide indexed and associative iterables.
     */
    public static function iterableDataProvider(): Generator
    {
        yield [['a', 'b', 'c']];

        yield [['foo' => 'a', 'bar' => 'b', 'baz' => 'c']];
    }

    public function testWithProgressBarInteger(): void
    {
        $command = new CommandInteractsWithIO;
        $bufferedOutput = new BufferedOutput;
        $command->setOutput(new OutputStyle(new ArgvInput, $bufferedOutput));

        $totalSteps = 5;

        $called = false;
        $command->withProgressBar($totalSteps, function (ProgressBar $bar) use (&$called, $totalSteps): void {
            $this->assertInstanceOf(ProgressBar::class, $bar);
            $this->assertSame($totalSteps, $bar->getMaxSteps());
            $called = true;
        });

        $this->assertTrue($called);
    }

    public function testWithProgressBarSupportsGeneratorsWithoutPrecounting(): void
    {
        $command = new CommandInteractsWithIO;
        $bufferedOutput = new BufferedOutput;
        $output = Double::for(new OutputStyle(new ArgvInput, $bufferedOutput))->passthru();
        $command->setOutput($output);

        $generator = (function () {
            yield 'first' => 'a';
            yield 'second' => 'b';
        })();

        $output->expects('createProgressBar')
            ->with(0)
            ->resolves(fn (int $steps): ProgressBar => new ProgressBar($bufferedOutput, $steps));

        $values = [];
        $result = $command->withProgressBar($generator, function (string $value, ProgressBar $bar, string $key) use (&$values): void {
            $this->assertSame(0, $bar->getMaxSteps());
            $values[$key] = $value;
        });

        $this->assertSame(['first' => 'a', 'second' => 'b'], $values);
        $this->assertSame($generator, $result);
    }

    public function testAskWithCompletionAcceptsGeneratorValues(): void
    {
        $command = new CommandInteractsWithIO;
        $output = Double::for(OutputStyle::class)->strict();
        $command->setOutput($output);

        $choices = (function () {
            yield 'alpha';
            yield 'bravo';
        })();

        $output->expects('askQuestion')
            ->with(Argument::capture($question))
            ->returns('bravo');

        $this->assertSame('bravo', $command->anticipate('Choose', $choices));
        $this->assertInstanceOf(Question::class, $question);
        $this->assertSame(['alpha', 'bravo'], $question->getAutocompleterValues());
    }
}

class CommandInteractsWithIO extends Command
{
    use InteractsWithIO;
}
