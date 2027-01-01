<?php

declare(strict_types=1);

namespace Hypervel\Console\Concerns;

use Hypervel\Support\Stringable;
use Symfony\Component\Console\Input\InputOption;

trait CreatesMatchingTest
{
    /**
     * Add the standard command options for generating matching tests.
     */
    protected function addTestOptions(): void
    {
        foreach (['test', 'phpunit'] as $option) {
            $this->getDefinition()->addOption(new InputOption(
                $option,
                null,
                InputOption::VALUE_NONE,
                "Generate an accompanying PHPUnit test for the {$this->type}"
            ));
        }
    }

    /**
     * Create the matching test case if requested, failing the command when it cannot be created.
     */
    protected function handleTestCreation(string $path): void
    {
        if (! $this->option('test') && ! $this->option('phpunit')) {
            return;
        }

        $name = (new Stringable($path))->after($this->sourcePath())->beforeLast('.php')->append('Test')->value();

        $status = $this->call('make:test', [
            'name' => $name,
            '--force' => $this->hasOption('force') && $this->option('force'),
        ]);

        if ($status !== self::SUCCESS) {
            $this->fail("The test [{$name}] was not created.");
        }
    }
}
