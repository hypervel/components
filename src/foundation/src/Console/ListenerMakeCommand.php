<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Prompts\suggest;
use function str_replace;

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
        if ($event !== '') {
            $event = $this->qualifyReference($event, $this->rootNamespace() . 'Events\\', 'make:event');
        }

        $stub = str_replace(
            ['DummyEvent', '{{ event }}'],
            class_basename($event),
            parent::buildClass($name)
        );

        return str_replace(
            ['DummyFullEvent', '{{ eventNamespace }}'],
            $event,
            $stub
        );
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        if ($this->option('queued')) {
            return $this->option('event')
                ? $this->paths()->stub(__DIR__ . '/stubs/listener.typed.queued.stub')
                : $this->paths()->stub(__DIR__ . '/stubs/listener.queued.stub');
        }

        return $this->option('event')
            ? $this->paths()->stub(__DIR__ . '/stubs/listener.typed.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/listener.stub');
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
