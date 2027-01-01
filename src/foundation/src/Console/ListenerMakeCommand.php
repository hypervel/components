<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Prompts\suggest;
use function str_replace;

class ListenerMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:listener
                    {name : The name of the listener}
                    {--e|event= : The event class being listened for}
                    {--f|force : Create the class even if the listener already exists}
                    {--queued : Indicates the event listener should be queued}
                    {--test : Generate an accompanying PHPUnit test}';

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
        $stub = parent::buildClass($name);
        $event = $this->optionString('event');
        if ($event === null) {
            return $stub;
        }

        $event = $this->qualifyReference($event, $this->rootNamespace() . 'Events\\', 'make:event');

        return str_replace(
            ['{{ event }}', '{{ eventNamespace }}'],
            [class_basename($event), $event],
            $stub,
        );
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        $hasEvent = $this->optionString('event') !== null;
        if ($this->option('queued')) {
            return $hasEvent
                ? $this->paths()->stub(__DIR__ . '/stubs/listener.typed.queued.stub')
                : $this->paths()->stub(__DIR__ . '/stubs/listener.queued.stub');
        }

        return $hasEvent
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
        if ($this->didReceiveOptions($input)) {
            return;
        }

        $event = suggest(
            'What event should be listened for? (Optional)',
            $this->possibleEvents(),
        );

        if ($event !== '') {
            $input->setOption('event', $event);
        }
    }
}
