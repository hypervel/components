<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\GeneratorCommand;

use function str_replace;

class ChannelMakeCommand extends GeneratorCommand
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:channel
                    {name : The name of the channel}
                    {--f|force : Create the class even if the channel already exists}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new channel class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Channel';

    /**
     * Build the class with the given name.
     */
    protected function buildClass(string $name): string
    {
        return str_replace(
            ['DummyUser', '{{ userModel }}'],
            class_basename($this->userProviderModel()),
            parent::buildClass($name)
        );
    }

    /**
     * Get the model for the default guard's user provider.
     */
    protected function userProviderModel(): string
    {
        return parent::userProviderModel() ?: $this->qualifyModel('User');
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->paths()->stub(__DIR__ . '/stubs/channel.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Broadcasting';
    }
}
