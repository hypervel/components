<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Concerns\CreatesMatchingTest;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Override;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Prompts\confirm;
use function Hypervel\Prompts\text;
use function is_string;
use function str_replace;

class NotificationMakeCommand extends GeneratorCommand
{
    use CreatesMatchingTest;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'make:notification
                    {name : The name of the notification}
                    {--f|force : Create the class even if the notification already exists}
                    {--m|markdown= : Create a new Markdown template for the notification}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a new notification class';

    /**
     * The type of class being generated.
     */
    protected string $type = 'Notification';

    /**
     * Configure the command's default values.
     */
    #[Override]
    protected function configureDefaults(): void
    {
        // Default to false to distinguish "not passed" from "passed with no value"...
        $this->getDefinition()->getOption('markdown')->setDefault(false);
    }

    protected function generate(): void
    {
        parent::generate();

        if ($this->option('markdown') !== false) {
            $path = $this->viewPath($this->getView()) . '.blade.php';
            $this->queueFile($path, $this->files->get($this->paths()->stub(__DIR__ . '/stubs/markdown.stub')), 'View', reuse: true);
        }
    }

    /**
     * Build the class with the given name.
     */
    protected function buildClass(string $name): string
    {
        $class = parent::buildClass($name);

        if ($this->option('markdown') !== false) {
            $class = str_replace('{{ view }}', $this->qualifyView($this->getView()), $class);
        }

        return $class;
    }

    /**
     * Get the stub file for the generator.
     */
    protected function getStub(): string
    {
        return $this->option('markdown') !== false
            ? $this->paths()->stub(__DIR__ . '/stubs/markdown-notification.stub')
            : $this->paths()->stub(__DIR__ . '/stubs/notification.stub');
    }

    /**
     * Get the default namespace for the class.
     */
    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Notifications';
    }

    /**
     * Interact further with the user if they were prompted for missing arguments.
     */
    protected function afterPromptingForMissingArguments(InputInterface $input, OutputInterface $output): void
    {
        if ($this->didReceiveOptions($input)) {
            return;
        }

        $wantsMarkdownView = confirm('Would you like to create a markdown view?');

        if ($wantsMarkdownView) {
            $markdownView = text('What should the markdown view be named?', default: $this->getView());

            $input->setOption('markdown', $markdownView);
        }
    }

    /**
     * Get the view name.
     */
    protected function getView(): string
    {
        $view = $this->option('markdown');
        if (is_string($view) && $view !== '') {
            return $view;
        }

        return (new Stringable($this->relativeClassName()))->replace('\\', '/')->explode('/')
            ->map(fn (string $path): string => Str::kebab($path))
            ->prepend('mail')
            ->implode('.');
    }
}
