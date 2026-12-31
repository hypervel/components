<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Hypervel\Console\OutputStyle;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Console\Fixtures\FakeCommandWithPromptValidation;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;
use Throwable;

use function touch;

class ArtisanCommandTest extends TestCase
{
    public function testConsoleCommandPasses(): void
    {
        Artisan::command('exit', fn () => 0);

        $this->artisan('exit')
            ->assertSuccessful();
    }

    public function testConsoleCommandFails(): void
    {
        Artisan::command('exit', fn () => 1);

        $this->expectExceptionObject(new AssertionFailedError('Expected status code 0 but received 1.'));

        $this->artisan('exit')
            ->assertSuccessful();
    }

    public function testConsoleCommandPassesWithOutput(): void
    {
        $this->registerSurveyCommand();

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->answer('Which language do you prefer?', 'PHP');

        $this->artisan('survey', input: $input)
            ->assertLine('Your name is John Doe and you prefer PHP.')
            ->assertMissingLine('Your name is John Doe and you prefer Ruby.')
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesWithRepeatingOutput(): void
    {
        $this->registerSlimCommand();

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('What?', 'John')
            ->answer('Huh?', 'John');

        $this->artisan('slim', input: $input)
            ->assertLinesInOrder([
                'John',
                'John',
                'John',
            ])
            ->assertMissingLine('Doe')
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsFromUnexpectedOutput(): void
    {
        $this->registerSurveyCommand();

        $this->expectExceptionObject(new AssertionFailedError('Output "Your name is John and you prefer PHP." was printed.'));

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John')
            ->answer('Which language do you prefer?', 'PHP');

        $this->artisan('survey', input: $input)
            ->assertMissingLine('Your name is John and you prefer PHP.')
            ->assertExitCode(0);
    }

    #[TestWith([null])]
    #[TestWith(['substring'])]
    #[TestWith(['line'])]
    #[TestWith(['any'])]
    public function testConsoleCommandFailsFromUnexpectedOutputSubstring(?string $check): void
    {
        $this->registerContainsCommand();
        $result = $this->artisan('contains')->assertExitCode(0);

        match ($check) {
            'substring' => $result->assertOutputContains('My name'),
            'line' => $result->assertLine('My name is John Doe'),
            'any' => $result->assertHasOutput(),
            null => null,
        };

        $this->expectExceptionObject(new AssertionFailedError('Output "John Doe" was printed.'));
        $result->assertOutputMissing('John Doe');
    }

    public function testConsoleCommandFailsFromMissingOutput(): void
    {
        $this->registerSurveyCommand();

        $this->expectExceptionObject(new AssertionFailedError("Output \"Your name is John Doe and you prefer PHP.\" was not printed.\n\nCommand output\nYour name is John Doe and you prefer Ruby."));

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->answer('Which language do you prefer?', 'Ruby');

        $this->artisan('survey', input: $input)
            ->assertLine('Your name is John Doe and you prefer PHP.')
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsFromExitCodeMismatch(): void
    {
        $this->registerSurveyCommand();

        $this->expectExceptionObject(new AssertionFailedError("Expected status code 1 but received 0.\n\nCommand output\nYour name is John Doe and you prefer PHP."));

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->answer('Which language do you prefer?', 'PHP');

        $this->artisan('survey', input: $input)
            ->assertExitCode(1);
    }

    public function testFailedCommandAssertionStillRejectsSuccessWhenAnotherCodeIsExcluded(): void
    {
        Artisan::command('publish', function () {
            $this->line('Published.');

            return Command::SUCCESS;
        });

        $this->expectExceptionObject(new AssertionFailedError("Unexpected status code 0 was received.\n\nCommand output\nPublished."));

        $this->artisan('publish')->assertFailed()->assertNotExitCode(Command::INVALID);
    }

    public function testConsoleCommandFailsFromUnOrderedOutput(): void
    {
        $this->registerSlimCommand();

        $this->expectExceptionObject(new AssertionFailedError("Output \"Danger\" was missing or out of order.\n\nCommand output\nJohn\nDanger\nDoe"));

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('What?', 'Danger')
            ->answer('Huh?', 'Doe');

        $this->artisan('slim', input: $input)
            ->assertLinesInOrder([
                'John',
                'Doe',
                'Danger',
            ])
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfTheOutputContains(): void
    {
        $this->registerContainsCommand();

        $this->artisan('contains')
            ->assertOutputContains('John Doe')
            ->assertOutputContains('My name')
            ->assertExitCode(0);
    }

    public function testOutputExpectationsCountAsAssertions(): void
    {
        $this->registerContainsCommand();
        $before = Assert::getCount();

        $this->artisan('contains')
            ->assertLine('My name is John Doe')
            ->assertOutputContains('John')
            ->assertMissingLine('Doe')
            ->assertOutputMissing('Ruby');

        $this->assertSame(4, Assert::getCount() - $before);
    }

    public function testQuestionExpectationsCountAsAssertions(): void
    {
        $this->registerSlimCommand();
        $before = Assert::getCount();

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('What?', 'Doe')
            ->answer('Huh?', 'PHP');

        (void) $this->artisan('slim', input: $input);

        $this->assertSame(3, Assert::getCount() - $before);
    }

    public function testConsoleCommandPassesIfOutputsSomething(): void
    {
        $this->registerContainsCommand();

        $this->artisan('contains')
            ->assertHasOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfoutputsIsSomethingAndIsTheExpectedOutput(): void
    {
        $this->registerContainsCommand();

        $this->artisan('contains')
            ->assertLine('My name is John Doe')
            ->assertHasOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailIfDoesntOutputSomething(): void
    {
        Artisan::command('exit {code}', fn (): int => (int) $this->argument('code'));

        $this->expectExceptionObject(new AssertionFailedError('No output was printed.'));

        $this->artisan('exit', ['code' => 0])
            ->assertHasOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailIfDoesntOutputSomethingAndIsNotTheExpectedOutput(): void
    {
        Artisan::command('exit {code}', fn (): int => (int) $this->argument('code'));

        $this->expectExceptionObject(new AssertionFailedError('Output "My name is John Doe" was not printed.'));

        $this->artisan('exit', ['code' => 0])
            ->assertLine('My name is John Doe')
            ->assertHasOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfDoesNotOutputAnything(): void
    {
        Artisan::command('exit', fn () => 0);

        $this->artisan('exit')
            ->assertNoOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfDoesNotOutputAnythingAndIsNotTheExpectedOutput(): void
    {
        Artisan::command('exit', fn () => 0);

        $this->artisan('exit')
            ->assertNoOutput()
            ->assertMissingLine('My name is John Doe')
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfExpectsOutputAndThereIsInteractions(): void
    {
        $this->registerInteractionsCommand();

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->choice('Which language do you prefer?', 'PHP', ['PHP', 'PHP', 'PHP'])
            ->confirm('Do you want to continue?', false);

        $this->artisan('interactions', ['--no-interaction' => true], input: $input)
            ->assertHasOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsIfDoesntExpectOutputButThereIsInteractions(): void
    {
        $this->registerInteractionsCommand();

        $this->expectExceptionObject(new AssertionFailedError('Expected no output.'));

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->choice('Which language do you prefer?', 'PHP', ['PHP', 'PHP', 'PHP'])
            ->confirm('Do you want to continue?', false);

        $this->artisan('interactions', ['--no-interaction' => true], input: $input)
            ->assertNoOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsIfDoesntExpectOutputButOutputsSomething(): void
    {
        $this->registerContainsCommand();

        $this->expectExceptionObject(new AssertionFailedError('Expected no output.'));

        $this->artisan('contains')
            ->assertNoOutput()
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsIfDoesntExpectOutputAndDoesExpectOutput(): void
    {
        $this->registerContainsCommand();

        $this->expectExceptionObject(new AssertionFailedError('Expected no output.'));

        $this->artisan('contains')
            ->assertNoOutput()
            ->assertMissingLine('My name is John Doe')
            ->assertExitCode(0);
    }

    public function testEmptySubstringCannotProveThereWasOutput(): void
    {
        Artisan::command('silent', fn () => 0);
        $result = $this->artisan('silent')->assertSuccessful();

        $this->expectException(AssertionFailedError::class);
        $result->assertOutputContains('');
    }

    public function testConsoleCommandFailsIfTheOutputDoesNotContain(): void
    {
        $this->registerContainsCommand();

        $this->expectExceptionObject(new AssertionFailedError('Output does not contain "Doe John".'));

        $this->artisan('contains')
            ->assertOutputContains('Doe John')
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsFromUnexpectedQuestion(): void
    {
        $this->registerSlimCommand();

        $this->expectExceptionObject(new AssertionFailedError('Unexpected question "What?" was asked.'));

        (void) $this->artisan('slim', input: (new ConsoleInput)->answer('Who?', 'John'));
    }

    public function testConsoleCommandFailsFromUnaskedQuestion(): void
    {
        $this->registerSlimCommand();

        $this->expectExceptionObject(new AssertionFailedError('Question "When?" was not asked.'));

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('What?', 'Danger')
            ->answer('Huh?', 'Doe')
            ->answer('When?', 'Now');

        (void) $this->artisan('slim', input: $input);
    }

    public function testConsoleCommandFailsFromUnorderedQuestions(): void
    {
        $this->registerSlimCommand();

        $this->expectExceptionObject(new AssertionFailedError('Expected question "Huh?", got "What?".'));

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('Huh?', 'Doe')
            ->answer('What?', 'Danger');

        (void) $this->artisan('slim', input: $input);
    }

    public function testEarlyConfirmationReportsTheQuestionOrder(): void
    {
        Artisan::command('check', fn () => $this->confirm('Continue?'));
        $input = (new ConsoleInput)->answer('Name?', 'John')->confirm('Continue?', true);

        $this->expectExceptionObject(new AssertionFailedError('Expected question "Name?", got "Continue?".'));
        (void) $this->artisan('check', input: $input);
    }

    public function testConsoleCommandFailsFromUnexpectedQuestionTheCommandSwallows(): void
    {
        Artisan::command('swallow', function () {
            try {
                $this->ask('Who?');
            } catch (Throwable) {
            }
        });

        $this->expectExceptionObject(new AssertionFailedError('Unexpected question "Who?" was asked.'));

        (void) $this->artisan('swallow');
    }

    public function testConsoleCommandPassesIfOneLineContainsSeveralExpectedSubstrings(): void
    {
        $this->registerContainsCommand();

        $this->artisan('contains')
            ->assertLine('My name is John Doe')
            ->assertOutputContains('John')
            ->assertOutputContains('Doe')
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsIfExpectedOutputContainsAnUnexpectedSubstring(): void
    {
        $this->registerContainsCommand();

        $this->expectExceptionObject(new AssertionFailedError('Output "Doe" was printed.'));

        $this->artisan('contains')
            ->assertOutputContains('John')
            ->assertOutputMissing('Doe')
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsIfOutputsSomethingUnexpected(): void
    {
        $this->registerContainsCommand();

        $this->expectExceptionObject(new AssertionFailedError("Output \"My name is John Doe\" was printed.\n\nCommand output\nMy name is John Doe"));

        $this->artisan('contains')
            ->assertHasOutput()
            ->assertMissingLine('My name is John Doe')
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesIfExpectedOutputRepeatsAfterLaterOutput(): void
    {
        $this->registerSlimCommand();

        $input = (new ConsoleInput)
            ->answer('Who?', 'John')
            ->answer('What?', 'Doe')
            ->answer('Huh?', 'John');

        $this->artisan('slim', input: $input)
            ->assertLinesInOrder([
                'John',
                'Doe',
            ])
            ->assertExitCode(0);
    }

    public function testConsoleCommandPassesWithExpectedTable(): void
    {
        $this->registerInteractionsCommand();

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->choice('Which language do you prefer?', 'PHP', ['PHP', 'PHP', 'PHP'])
            ->confirm('Do you want to continue?', true);

        $this->artisan('interactions', ['--no-interaction' => true], input: $input)
            ->assertTable(['Name', 'Email'], [
                ['John Doe', 'john@example.com'],
            ])
            ->assertExitCode(0);
    }

    public function testConsoleCommandFailsWithDifferentTable(): void
    {
        $this->registerInteractionsCommand();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('| John Doe | john@example.net |');

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->choice('Which language do you prefer?', 'PHP', ['PHP', 'PHP', 'PHP'])
            ->confirm('Do you want to continue?', true);

        $this->artisan('interactions', ['--no-interaction' => true], input: $input)
            ->assertTable(['Name', 'Email'], [
                ['John Doe', 'john@example.net'],
            ])
            ->assertExitCode(0);
    }

    public function testTableAssertionRejectsUnexpectedRows(): void
    {
        Artisan::command('tenants', function () {
            $this->table(['Tenant'], [['Acme'], ['Extra'], ['Beta']]);
        });

        $result = $this->artisan('tenants')->assertSuccessful();

        $this->expectException(AssertionFailedError::class);
        $result->assertTable(['Tenant'], [['Acme'], ['Beta']]);
    }

    public function testConsoleCommandFailsWithDifferentChoices(): void
    {
        $this->registerSurveyCommand();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Question "Which language do you prefer?" has different options.');

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'John Doe')
            ->choice('Which language do you prefer?', 'PHP', ['PHP', 'Ruby', 'Go']);

        (void) $this->artisan('survey', input: $input);
    }

    public function testConsoleCommandExpectsChoiceAcceptsIntegerAnswer(): void
    {
        $selected = null;

        Artisan::command('pick-number', function () use (&$selected) {
            $selected = $this->choice('Pick a number', [1, 2, 4, 8]);
        });

        $this->artisan('pick-number', input: (new ConsoleInput)->choice('Pick a number', 4, [1, 2, 4, 8]))
            ->assertExitCode(0);

        $this->assertSame(4, $selected);
    }

    #[TestWith(['Two', '2', null])]
    #[TestWith(['2', '2', "Choose from 'Two', 'Four'"])]
    #[TestWith(['Two', 'Two', "Choose from '2', '4'"])]
    #[TestWith(['Two', 2, "Choose from '2', '4'"])]
    public function testSparseChoicesReturnValuesForCommandsAndKeysForPrompts(string $command, string|int $prompt, ?string $error): void
    {
        Artisan::command('pick', function () {
            $options = [2 => 'Two', 4 => 'Four'];
            $this->choice('Command', $options);
            $this->components->choice('Prompt', $options);
        });

        $input = (new ConsoleInput)->answer('Command', $command)->answer('Prompt', $prompt);
        if ($error === null) {
            $this->artisan('pick', input: $input)->assertSuccessful();
            return;
        }

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains($error);
        (void) $this->artisan('pick', input: $input);
    }

    #[TestWith([4])]
    #[TestWith([[2, '4']])]
    #[TestWith([['number' => 2]])]
    public function testMultiselectRequiresAListOfOfferedValues(int|array $answer): void
    {
        Artisan::command('numbers', function () {
            $this->choice('Numbers', [2, 4], multiple: true);
        });

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Numbers');
        (void) $this->artisan('numbers', input: (new ConsoleInput)->choice('Numbers', $answer, [2, 4]));
    }

    public function testConsoleCommandExpectationsDoNotLeakIntoNestedCommands(): void
    {
        $this->registerContainsCommand();

        $test = $this;

        Artisan::command('outer', function () use ($test) {
            $this->line('Outer');

            $test->artisan('contains')->assertLine('My name is John Doe');

            $this->line($this->ask('Finish?'));
        });

        $this->artisan('outer', input: (new ConsoleInput)->answer('Finish?', 'Done'))
            ->assertLinesInOrder([
                'Outer',
                'Done',
            ])
            ->assertExitCode(0);
    }

    public function testConsoleOutputCanBeCheckedAgainstAnOrderedList(): void
    {
        Artisan::command('new-england', function () {
            $this->line('The region of New England consists of the following states:');
            $this->info('Connecticut');
            $this->info('Maine');
            $this->info('Massachusetts');
            $this->info('New Hampshire');
            $this->info('Rhode Island');
            $this->info('Vermont');
        });

        $newEngland = [
            'Connecticut',
            'Maine',
            'Massachusetts',
            'New Hampshire',
            'Rhode Island',
            'Vermont',
        ];

        $this->artisan('new-england')
            ->assertLinesInOrder(['The region of New England consists of the following states:', ...$newEngland])
            ->assertExitCode(0);
    }

    public function testSilentNestedCommandDoesNotWriteToOuterOutput(): void
    {
        $test = $this;
        Artisan::command('test:child', function () use ($test) {
            $test->assertSame('Yes', $this->ask('Continue?'));
            $this->line('Hidden');
        });

        Artisan::command('test:parent', function () {
            $this->callSilent('test:child');
            $this->line('Visible');
        });

        $this->artisan('test:parent', input: (new ConsoleInput)->answer('Continue?', 'Yes'))->assertLine('Visible')->assertMissingLine('Hidden');
    }

    public function testBufferedNestedCommandUsesItsBufferAndTheTestAnswers(): void
    {
        Artisan::command('test:child', function () {
            $this->line('Answer ' . $this->ask('Color?'));
        });

        $test = $this;
        Artisan::command('test:parent', function () use ($test) {
            Artisan::call('test:child', [], $buffer = new BufferedOutput);
            $test->assertSame('Answer blue' . PHP_EOL, $buffer->fetch());
        });

        $this->artisan('test:parent', input: (new ConsoleInput)->answer('Color?', 'blue'))->assertNoOutput();
    }

    public function testUnexpectedQuestionInBufferedNestedCommandFails(): void
    {
        Artisan::command('test:child', function () {
            $this->ask('Color?');
        });
        Artisan::command('test:parent', fn () => Artisan::call('test:child'));

        $this->expectExceptionObject(new AssertionFailedError('Unexpected question "Color?" was asked.'));
        (void) $this->artisan('test:parent');
    }

    public function testRepeatedQuestionsCheckEachSetOfChoicesEvenWhenTheCommandCatchesTheFailure(): void
    {
        Artisan::command('choose', function () {
            try {
                $this->choice('Pick', ['a', 'b']);
                $this->choice('Pick', ['x', 'y']);
            } catch (Throwable) {
            }
        });

        $input = (new ConsoleInput)
            ->choice('Pick', 'a', ['a', 'b'])
            ->choice('Pick', 'x', ['x', 'y']);
        $this->artisan('choose', input: $input)->assertSuccessful();

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Question "Pick" has different options.');
        $input = (new ConsoleInput)
            ->choice('Pick', 'a', ['a', 'b'])
            ->choice('Pick', 'x', ['x', 'z']);

        (void) $this->artisan('choose', input: $input);
    }

    public function testStringAnswersCannotApproveAConfirmation(): void
    {
        Artisan::command('check', fn () => $this->confirm('Continue?'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('confirm()');
        (void) $this->artisan('check', input: (new ConsoleInput)->answer('Continue?', 'no'));
    }

    public function testConfirmationCannotAnswerATextQuestion(): void
    {
        $this->registerSlimCommand();

        $this->expectExceptionObject(new AssertionFailedError('Question "Who?" is not a confirmation. Use answer() or choice().'));
        (void) $this->artisan('slim', input: (new ConsoleInput)->confirm('Who?', true));
    }

    /**
     * PromptValidationException is intentional control flow for prompt validation failures.
     * It should produce a FAILURE exit code and show the validation message, not render
     * as an unhandled exception error.
     */
    public function testPromptValidationExceptionProducesFailureWithoutErrorOutput(): void
    {
        $this->app->make(Kernel::class)->registerCommand(new FakeCommandWithPromptValidation);

        $this->artisan('fake-prompt-validation-test', input: (new ConsoleInput)->answer('What is your name?', ''))
            ->assertOutputContains('Required!')
            ->assertOutputMissing('PromptValidationException')
            ->assertFailed();
    }

    public function testConsoleCommandFailsFromZeroAsUnexpectedOutput(): void
    {
        Artisan::command('zero-output', function (): void {
            $this->line('0');
        });

        $this->expectExceptionObject(new AssertionFailedError('Output "0" was printed.'));

        $this->artisan('zero-output')->assertMissingLine('0');
    }

    public function testConsoleCommandFailsFromZeroAsUnexpectedOutputSubstring(): void
    {
        Artisan::command('zero-substring', function (): void {
            $this->line('value 0');
        });

        $this->expectExceptionObject(new AssertionFailedError('Output "0" was printed.'));

        $this->artisan('zero-substring')->assertOutputMissing('0');
    }

    public function testCommandFailureAfterOutputPropagatesAndRestoresInput(): void
    {
        $error = new RuntimeException('Command failed');
        Artisan::command('test:throw', function () use ($error) {
            $this->line('Partial output');

            throw $error;
        });

        try {
            (void) $this->artisan('test:throw', input: (new ConsoleInput)->answer('Unused?', 'Never'));
            $this->fail('The command did not fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($error, $exception);
        }

        $this->assertNull(CoroutineContext::get(OutputStyle::QUESTION_ANSWERER_CONTEXT_KEY));
        $this->registerContainsCommand();
        $this->artisan('contains')->assertLine('My name is John Doe')->assertSuccessful();
    }

    public function testOwnedCommandStopsPoolMaintenanceAndLetsApplicationTimersFinish(): void
    {
        $directory = ParallelTesting::tempDir('CommandPoolMaintenance');
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);
        $database = $directory . '/database.sqlite';
        touch($database);

        try {
            $process = new Process(
                [PHP_BINARY, __DIR__ . '/Fixtures/CommandPoolMaintenance.php', BASE_PATH, $database],
                timeout: 15,
            );
            $process->mustRun();

            $this->assertStringContainsString('maintenance timers: 1', $process->getOutput());
            $this->assertStringContainsString('application timer completed', $process->getOutput());
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testResultsKeepTheirOwnOutputAndExitCodeWithoutRunningAgain(): void
    {
        $calls = 0;
        Artisan::command('report', function () use (&$calls) {
            ++$calls;
            $this->getOutput()->write('Ready');
            $this->line(" now\r\n\n0");

            return 7;
        });
        Artisan::command('silent', fn () => 0);

        $report = $this->artisan('report');
        $silent = $this->artisan('silent');

        $this->assertSame(1, $calls);
        $this->assertSame(7, $report->exitCode());
        $this->assertSame("Ready now\r\n\n0\n", $report->output());
        $report->assertHasOutput()->assertLinesInOrder(['Ready now', '', '0']);
        $silent->assertSuccessful()->assertNoOutput();
    }

    protected function registerSurveyCommand(): void
    {
        Artisan::command('survey', function () {
            $name = $this->ask('What is your name?');

            $language = $this->choice('Which language do you prefer?', [
                'PHP',
                'Ruby',
                'Python',
            ]);

            $this->line("Your name is {$name} and you prefer {$language}.");
        });
    }

    protected function registerContainsCommand(): void
    {
        Artisan::command('contains', function () {
            $this->line('My name is John Doe');
        });
    }

    protected function registerInteractionsCommand(): void
    {
        Artisan::command('interactions', function () {
            $this->ask('What is your name?');
            $this->choice('Which language do you prefer?', [
                'PHP',
                'PHP',
                'PHP',
            ]);

            $this->table(['Name', 'Email'], [
                ['John Doe', 'john@example.com'],
            ]);

            $this->confirm('Do you want to continue?', true);
        });
    }

    protected function registerSlimCommand(): void
    {
        Artisan::command('slim', function () {
            $this->line($this->ask('Who?'));
            $this->line($this->ask('What?'));
            $this->line($this->ask('Huh?'));
        });
    }
}
