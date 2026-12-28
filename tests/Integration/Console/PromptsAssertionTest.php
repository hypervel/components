<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Prompts\Prompt;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Output\NullOutput;

use function Hypervel\Prompts\alert;
use function Hypervel\Prompts\autocomplete;
use function Hypervel\Prompts\confirm;
use function Hypervel\Prompts\error;
use function Hypervel\Prompts\info;
use function Hypervel\Prompts\intro;
use function Hypervel\Prompts\multisearch;
use function Hypervel\Prompts\multiselect;
use function Hypervel\Prompts\number;
use function Hypervel\Prompts\outro;
use function Hypervel\Prompts\password;
use function Hypervel\Prompts\pause;
use function Hypervel\Prompts\search;
use function Hypervel\Prompts\select;
use function Hypervel\Prompts\suggest;
use function Hypervel\Prompts\table;
use function Hypervel\Prompts\text;
use function Hypervel\Prompts\textarea;
use function Hypervel\Prompts\warning;
use function implode;
use function sprintf;
use function str_contains;

class PromptsAssertionTest extends TestCase
{
    public function testAssertionForTextPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:text';

                public function handle(): void
                {
                    $name = text('What is your name?', 'John');

                    $this->line($name);
                }
            }
        );

        $this
            ->artisan('test:text', input: (new ConsoleInput)->answer('What is your name?', 'Jane'))
            ->assertLine('Jane');
    }

    public function testAssertionForPausePrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class($this) extends Command {
                protected ?string $signature = 'test:pause';

                public function __construct(public PromptsAssertionTest $test)
                {
                    parent::__construct();
                }

                public function handle(): void
                {
                    $value = pause('Press any key to continue...');
                    $this->test->assertEquals(true, $value);
                }
            }
        );

        $this
            ->artisan('test:pause', input: (new ConsoleInput)->answer('Press any key to continue...', ''))->assertSuccessful();
    }

    public function testAssertionForTextareaPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:textarea';

                public function handle(): void
                {
                    $name = textarea('What is your name?', 'John');

                    $this->line($name);
                }
            }
        );

        $this
            ->artisan('test:textarea', input: (new ConsoleInput)->answer('What is your name?', 'Jane'))
            ->assertLine('Jane');
    }

    public function testAssertionForNumberPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:number';

                /**
                 * Execute the console command.
                 */
                public function handle(): void
                {
                    $count = number('How many people?');

                    $this->line("There are {$count} people.");
                }
            }
        );

        $this
            ->artisan('test:number', input: (new ConsoleInput)->answer('How many people?', 5))
            ->assertLine('There are 5 people.');
    }

    public function testAssertionForSuggestPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:suggest';

                public function handle(): void
                {
                    $name = suggest('What is your name?', ['John', 'Jane']);

                    $this->line($name);
                }
            }
        );

        $this
            ->artisan('test:suggest', input: (new ConsoleInput)->choice('What is your name?', 'Joe', ['John', 'Jane']))
            ->assertLine('Joe');
    }

    public function testAssertionForAutocompletePrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:autocomplete';

                public function handle(): void
                {
                    $name = autocomplete('What is your name?', ['John', 'Jane']);

                    $this->line($name);
                }
            }
        );

        $this
            ->artisan('test:autocomplete', input: (new ConsoleInput)->choice('What is your name?', 'Joe', ['John', 'Jane']))
            ->assertLine('Joe');
    }

    public function testAssertionForPasswordPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:password';

                public function handle(): void
                {
                    $name = password('What is your password?');

                    $this->line($name);
                }
            }
        );

        $this
            ->artisan('test:password', input: (new ConsoleInput)->answer('What is your password?', 'secret'))
            ->assertLine('secret');
    }

    public function testAssertionForConfirmPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:confirm';

                public function handle(): void
                {
                    $confirmed = confirm('Is your name John?');

                    if ($confirmed) {
                        $this->line('Your name is John.');
                    } else {
                        $this->line('Your name is not John.');
                    }
                }
            }
        );

        $this
            ->artisan('test:confirm', input: (new ConsoleInput)->confirm('Is your name John?', false))
            ->assertLine('Your name is not John.');

        $this
            ->artisan('test:confirm', input: (new ConsoleInput)->confirm('Is your name John?', true))
            ->assertLine('Your name is John.');
    }

    public function testAssertionForSelectPromptWithAList(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:select';

                public function handle(): void
                {
                    $name = select(
                        label: 'What is your name?',
                        options: ['John', 'Jane']
                    );

                    $this->line("Your name is {$name}.");
                }
            }
        );

        $this
            ->artisan('test:select', input: (new ConsoleInput)->choice('What is your name?', 'Jane', ['John', 'Jane']))
            ->assertLine('Your name is Jane.');
    }

    public function testAssertionForSelectPromptWithAnAssociativeArray(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:select';

                public function handle(): void
                {
                    $name = select(
                        label: 'What is your name?',
                        options: ['john' => 'John', 'jane' => 'Jane']
                    );

                    $this->line("Your name is {$name}.");
                }
            }
        );

        $this
            ->artisan('test:select', input: (new ConsoleInput)->choice('What is your name?', 'jane', ['john' => 'John', 'jane' => 'Jane']))
            ->assertLine('Your name is jane.');
    }

    public function testAlternativeAssertionForSelectPromptWithAnAssociativeArray(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:select';

                public function handle(): void
                {
                    $name = select(
                        label: 'What is your name?',
                        options: ['john' => 'John', 'jane' => 'Jane']
                    );

                    $this->line("Your name is {$name}.");
                }
            }
        );

        $this
            ->artisan('test:select', input: (new ConsoleInput)->choice('What is your name?', 'jane', ['john', 'jane', 'John', 'Jane']))
            ->assertLine('Your name is jane.');
    }

    public function testAssertionForRequiredMultiselectPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:multiselect';

                public function handle(): void
                {
                    $names = multiselect(
                        label: 'Which names do you like?',
                        options: ['John', 'Jane', 'Sally', 'Jack'],
                        required: true
                    );

                    $this->line(sprintf('You like %s.', implode(', ', $names)));
                }
            }
        );

        $input = (new ConsoleInput)->choice('Which names do you like?', ['John', 'Jane'], ['John', 'Jane', 'Sally', 'Jack']);

        $this->artisan('test:multiselect', input: $input)
            ->assertLine('You like John, Jane.');
    }

    public function testAssertionForOptionalMultiselectPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:multiselect';

                public function handle(): void
                {
                    $names = multiselect(
                        label: 'Which names do you like?',
                        options: ['John', 'Jane', 'Sally', 'Jack'],
                    );

                    if (empty($names)) {
                        $this->line('You like nobody.');
                    } else {
                        $this->line(sprintf('You like %s.', implode(', ', $names)));
                    }
                }
            }
        );

        $input = (new ConsoleInput)->choice('Which names do you like?', ['John', 'Jane'], ['John', 'Jane', 'Sally', 'Jack']);

        $this->artisan('test:multiselect', input: $input)
            ->assertLine('You like John, Jane.');

        $input = (new ConsoleInput)->choice('Which names do you like?', ['None'], ['John', 'Jane', 'Sally', 'Jack']);

        $this->artisan('test:multiselect', input: $input)
            ->assertLine('You like nobody.');
    }

    public function testAssertionForSearchPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:search';

                public function handle(): void
                {
                    $options = collect(['John', 'Jane', 'Sally', 'Jack']);

                    $name = search(
                        label: 'What is your name?',
                        options: fn (string $value) => $value !== ''
                            ? $options->filter(fn ($title) => str_contains($title, $value))->values()->toArray()
                            : []
                    );

                    $this->line("Your name is {$name}.");
                }
            }
        );

        $input = (new ConsoleInput)
            ->answer('What is your name?', 'J')
            ->choice('What is your name?', 'Jane', ['John', 'Jane', 'Jack']);

        $this->artisan('test:search', input: $input)
            ->assertLine('Your name is Jane.');
    }

    public function testAssertionForMultisearchPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:multisearch';

                public function handle(): void
                {
                    $options = collect(['John', 'Jane', 'Sally', 'Jack']);

                    $names = multisearch(
                        label: 'Which names do you like?',
                        options: fn (string $value) => $value !== ''
                            ? $options->filter(fn ($title) => str_contains($title, $value))->values()->toArray()
                            : []
                    );

                    if (empty($names)) {
                        $this->line('You like nobody.');
                    } else {
                        $this->line(sprintf('You like %s.', implode(', ', $names)));
                    }
                }
            }
        );

        $input = (new ConsoleInput)
            ->answer('Which names do you like?', 'J')
            ->choice('Which names do you like?', ['John', 'Jane'], ['John', 'Jane', 'Jack']);

        $this->artisan('test:multisearch', input: $input)
            ->assertLine('You like John, Jane.');

        $input = (new ConsoleInput)
            ->answer('Which names do you like?', 'J')
            ->choice('Which names do you like?', [], ['John', 'Jane', 'Jack']);

        $this->artisan('test:multisearch', input: $input)
            ->assertLine('You like nobody.');
    }

    public function testAssertionForSelectPromptFollowedByMultisearchPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:select';

                public function handle(): void
                {
                    $name = select(
                        label: 'What is your name?',
                        options: ['John', 'Jane']
                    );

                    $titles = collect(['Mr', 'Mrs', 'Ms', 'Dr']);
                    $title = multisearch(
                        label: 'What is your title?',
                        options: fn (string $value) => $value !== ''
                            ? $titles->filter(fn ($title) => str_contains($title, $value))->values()->toArray()
                            : []
                    );

                    $this->line('I will refer to you ' . $title[0] . ' ' . $name . '.');
                }
            }
        );

        $input = (new ConsoleInput)
            ->choice('What is your name?', 'Jane', ['John', 'Jane'])
            ->answer('What is your title?', 'D')
            ->choice('What is your title?', ['Dr'], ['Dr']);

        $this->artisan('test:select', input: $input)
            ->assertLine('I will refer to you Dr Jane.');
    }

    public function testAssertionForSelectPromptWithDifferentOptions(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:select';

                public function handle(): void
                {
                    $name = select(
                        label: 'What is your name?',
                        options: ['john' => 'John', 'jane' => 'Jane']
                    );

                    $this->line("Your name is {$name}.");
                }
            }
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Question "What is your name?" has different options.');

        $input = (new ConsoleInput)->choice('What is your name?', 'jane', ['john' => 'John', 'sally' => 'Sally']);

        (void) $this->artisan('test:select', input: $input);
    }

    public function testAssertionForUnexpectedPrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:confirm';

                public function handle(): void
                {
                    confirm('Is your name John?');
                }
            }
        );

        $this->expectExceptionObject(new AssertionFailedError('Unexpected question "Is your name John?" was asked.'));

        (void) $this->artisan('test:confirm');
    }

    public function testAssertionForNotePrompts(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:notes';

                public function handle(): void
                {
                    intro('Starting');
                    info('Information');
                    warning('Careful');
                    error('Failure');
                    alert('Attention');
                    outro('Finished');
                }
            }
        );

        $this
            ->artisan('test:notes')
            ->assertPromptsIntro('Starting')
            ->assertPromptsInfo('Information')
            ->assertPromptsWarning('Careful')
            ->assertPromptsError('Failure')
            ->assertPromptsAlert('Attention')
            ->assertPromptsOutro('Finished');
    }

    public function testAssertionForMissingNotePrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:notes';

                public function handle(): void
                {
                    info('Information');
                }
            }
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Output does not contain "');

        $this
            ->artisan('test:notes')
            ->assertPromptsWarning('Information');
    }

    public function testPromptStylesCanBeCheckedAlongsidePlainCommandOutput(): void
    {
        Artisan::command('test:plain', function () {
            warning("First line\nSecond line");
            $this->info('Finished');
        });

        $this->artisan('test:plain', ['--no-ansi' => true])
            ->assertPromptsWarning('Second line')
            ->assertOutputContains('First line')
            ->assertLine('Finished');
    }

    public function testQuietCommandDoesNotSatisfyPromptExpectations(): void
    {
        Artisan::command('test:quiet', function () {
            info('Information');
        });

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Output does not contain "Information".');

        $this->artisan('test:quiet', ['--quiet' => true])->assertPromptsInfo('Information');
    }

    public function testDecoratedPromptAssertionsRecognizeInlineStyles(): void
    {
        Artisan::command('test:styled', fn () => warning('Check <info>disk</info>'));

        $this->artisan('test:styled', ['--ansi' => true])
            ->assertPromptsWarning('Check <info>disk</info>');
    }

    public function testNestedCommandRestoresOuterPromptOutput(): void
    {
        Artisan::command('test:inner', function () {
            info('Inside');
        });

        $test = $this;
        Artisan::command('test:outer', function () use ($test) {
            $test->artisan('test:inner')->assertPromptsInfo('Inside');
            warning('Outside');
            text('Continue?');
        });

        $this->artisan('test:outer', input: (new ConsoleInput)->answer('Continue?', 'yes'))->assertPromptsWarning('Outside');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPlainSymfonyCommandsRestoreParentPrompts(bool $throughArtisan): void
    {
        $error = new RuntimeException('Child failed');
        $child = (new SymfonyCommand('test:symfony'))->setCode(function () use ($throughArtisan, $error): int {
            Prompt::setOutput(new NullOutput);
            table(['Child'], [['<info>Hidden</info>']]);

            if (! $throughArtisan) {
                throw $error;
            }

            return 0;
        });
        $this->app->make(Kernel::class)->registerCommand($child);

        $test = $this;
        Artisan::command('test:parent', function () use ($throughArtisan, $error, $test) {
            if ($throughArtisan) {
                Artisan::call('test:symfony');
            } else {
                $failure = null;

                try {
                    $this->call('test:symfony');
                } catch (RuntimeException $caught) {
                    $failure = $caught;
                }

                $test->assertSame($error, $failure);
            }

            warning('Back in the parent');
        });

        $this->artisan('test:parent')->assertPromptsWarning('Back in the parent');
    }

    public function testFailingArtisanCallRestoresOuterPrompts(): void
    {
        $failure = new RuntimeException('Child failed');
        Artisan::command('test:inner', fn () => throw $failure);

        $test = $this;
        Artisan::command('test:outer', function () use ($test, $failure) {
            try {
                Artisan::call('test:inner');
            } catch (RuntimeException $caught) {
                $test->assertSame($failure, $caught);
                warning('Back in the parent');
                $this->line(text('Continue?'));
            }
        });

        $input = (new ConsoleInput)->answer('Continue?', 'yes');

        $this->artisan('test:outer', input: $input)->assertPromptsWarning('Back in the parent')->assertLine('yes');
    }

    public function testAssertionForTablePrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:table';

                public function handle(): void
                {
                    table(['Name', 'Email'], [
                        ['Taylor Otwell', 'taylor@hypervel.org'],
                        ['Jess Archer', 'jess@hypervel.org'],
                    ]);
                }
            }
        );

        $this
            ->artisan('test:table')
            ->assertPromptsTable(['Name', 'Email'], [
                ['Taylor Otwell', 'taylor@hypervel.org'],
                ['Jess Archer', 'jess@hypervel.org'],
            ]);
    }

    public function testAssertionForDifferentTablePrompt(): void
    {
        $this->app->make(Kernel::class)->registerCommand(
            new class extends Command {
                protected ?string $signature = 'test:table';

                public function handle(): void
                {
                    table(['Name', 'Email'], [
                        ['Taylor Otwell', 'taylor@hypervel.org'],
                    ]);
                }
            }
        );

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches('/Output does not contain ".*Command output.*Taylor Otwell/s');

        $this
            ->artisan('test:table')
            ->assertPromptsTable(['Name', 'Email'], [
                ['Jess Archer', 'jess@hypervel.org'],
            ]);
    }
}
