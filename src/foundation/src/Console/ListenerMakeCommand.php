<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function class_exists;
use function file_exists;
use function Hypervel\Prompts\suggest;
use function str_replace;
use function trim;

#[AsCommand(name: 'make:listener')]
class ListenerMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:listener
                    {name : The name of the listener}
                    {--e|event= : The event class being listened for}
                    {--f|force : Create the class even if the listener already exists}
                    {--queued : Indicates the event listener should be queued}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new event listener class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Listener';

    /**
     * Build the class with the given name.
     */
    protected function buildClass(string $name): string
    {
        $event = $this->option('event') ?? '';

        if (! Str::startsWith($event, [
            $this->hypervel->getNamespace(),
            'Hypervel',
            '\\',
        ])) {
            $event = $this->hypervel->getNamespace() . 'Events\\' . str_replace('/', '\\', $event);
        }

        $stub = str_replace(
            ['DummyEvent', '{{ event }}'],
            class_basename($event),
            parent::buildClass($name)
        );

        return str_replace(
            ['DummyFullEvent', '{{ eventNamespace }}'],
            trim($event, '\\'),
            $stub
        );
    }

    /**
     * Resolve the fully-qualified path to the stub.
     */
    protected function resolveStubPath(string $stub): string
    {
        return file_exists($customPath = $this->hypervel->basePath(trim($stub, '/')))
            ? $customPath
            : __DIR__ . $stub;
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        if ($this->option('queued')) {
            return $this->option('event')
                ? $this->resolveStubPath('/stubs/listener.typed.queued.stub')
                : $this->resolveStubPath('/stubs/listener.queued.stub');
        }

        return $this->option('event')
            ? $this->resolveStubPath('/stubs/listener.typed.stub')
            : $this->resolveStubPath('/stubs/listener.stub');
    }

    /**
     * Determine if the class already exists.
     */
    protected function alreadyExists(string $rawName): bool
    {
        return class_exists($this->qualifyClass($rawName));
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Listeners';
    }

    /**
     * Interact further with the user if they were prompted for missing arguments.
     */
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        if ($this->isReservedName($this->getNameInput()) || $this->didReceiveOptions($input)) {
            return;
        }

        $event = suggest(
            'What event should be listened for? (Optional)',
            $this->possibleEvents(),
        );

        if ($event) {
            $input->setOption('event', $event);
        }
    }
}
