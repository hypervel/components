<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\QuestionHelper;
use ReflectionProperty;
use Symfony\Component\Console\Helper\SymfonyQuestionHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function extract;
use function is_array;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;
use function Termwind\render;
use function Termwind\renderUsing;

abstract class Component
{
    /**
     * The list of mutators to apply on the view data.
     *
     * @var array<int, callable(string): string>
     */
    protected array $mutators;

    /**
     * Create a new component instance.
     */
    public function __construct(
        protected OutputInterface $output,
    ) {
    }

    /**
     * Render the given view.
     *
     * @param array<string, mixed> $data
     */
    protected function renderView(string $view, array $data, int $verbosity): void
    {
        renderUsing($this->output);

        // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
        render($this->compile($view, $data), $verbosity);
    }

    /**
     * Compile the given view contents.
     *
     * @param array<string, mixed> $data
     */
    protected function compile(string $view, array $data): string
    {
        extract($data);

        ob_start();

        include __DIR__ . '/../../../resources/views/components/' . $view . '.php';

        // @phpstan-ignore return.type (output buffering was started above)
        return tap(ob_get_contents(), function () {
            ob_end_clean();
        });
    }

    /**
     * Mutate the given data with the given set of mutators.
     *
     * @param array<array-key, string>|string $data
     * @param array<int, class-string<(callable(string): string)&object>> $mutators
     * @return ($data is string ? string : array<array-key, string>)
     */
    protected function mutate(array|string $data, array $mutators): array|string
    {
        foreach ($mutators as $mutator) {
            $mutator = new $mutator;

            if (is_array($data)) {
                foreach ($data as $key => $value) {
                    $data[$key] = $mutator($value);
                }
            } else {
                $data = $mutator($data);
            }
        }

        return $data;
    }

    /**
     * Perform a question using the component's question helper.
     */
    protected function usingQuestionHelper(callable $callable): mixed
    {
        $property = new ReflectionProperty(SymfonyStyle::class, 'questionHelper');

        $currentHelper = $property->isInitialized($this->output)
            ? $property->getValue($this->output)
            : new SymfonyQuestionHelper;

        $property->setValue($this->output, new QuestionHelper);

        try {
            return $callable();
        } finally {
            $property->setValue($this->output, $currentHelper);
        }
    }
}
