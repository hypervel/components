<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\PromptsValidationTest;

use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ConsoleInput;

use function Hypervel\Prompts\text;

class PromptsValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $kernel = $this->app->make(Kernel::class);

        $kernel->registerCommand(new ClosureValidationCommand);
        $kernel->registerCommand(new LaravelRulesCommand);
        $kernel->registerCommand(new MethodMessagesCommand);
        $kernel->registerCommand(new InlineMessagesCommand);
    }

    public function testValidationForPrompts(): void
    {
        $this
            ->artisan(ClosureValidationCommand::class, input: (new ConsoleInput)->answer('What is your name?', ''))
            ->assertOutputContains('Required!');
    }

    public function testValidationWithLaravelRulesAndNoCustomization(): void
    {
        $this
            ->artisan(LaravelRulesCommand::class, input: (new ConsoleInput)->answer('What is your name?', ''))
            ->assertOutputContains('The answer field is required.');
    }

    public function testValidationWithLaravelRulesInlineMessagesAndAttributes(): void
    {
        $this
            ->artisan(InlineMessagesCommand::class, input: (new ConsoleInput)->answer('What is your name?', ''))
            ->assertOutputContains('Your full name is mandatory.');
    }

    public function testValidationWithLaravelRulesMessagesAndAttributes(): void
    {
        $this
            ->artisan(MethodMessagesCommand::class, input: (new ConsoleInput)->answer('What is your name?', ''))
            ->assertOutputContains('Your full name is mandatory.');
    }
}

class ClosureValidationCommand extends Command
{
    protected ?string $signature = 'prompts-validation-test';

    public function handle(): void
    {
        text('What is your name?', validate: fn ($value) => $value === '' ? 'Required!' : null);
    }
}

class LaravelRulesCommand extends Command
{
    protected ?string $signature = 'prompts-laravel-rules-test';

    public function handle(): void
    {
        text('What is your name?', validate: 'required');
    }
}

class InlineMessagesCommand extends Command
{
    protected ?string $signature = 'prompts-laravel-rules-inline-test';

    public function handle(): void
    {
        text('What is your name?', validate: literal(
            rules: ['name' => 'required'],
            messages: ['name.required' => 'Your :attribute is mandatory.'],
            attributes: ['name' => 'full name'],
        ));
    }
}

class MethodMessagesCommand extends Command
{
    protected ?string $signature = 'prompts-laravel-rules-messages-attributes-test';

    public function handle(): void
    {
        text('What is your name?', validate: ['name' => 'required']);
    }

    protected function validationMessages(): array
    {
        return ['name.required' => 'Your :attribute is mandatory.'];
    }

    protected function validationAttributes(): array
    {
        return ['name' => 'full name'];
    }
}
