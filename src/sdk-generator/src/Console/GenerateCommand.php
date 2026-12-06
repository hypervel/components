<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Console;

use Hypervel\SdkGenerator\Definition\DefinitionConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\UnsafeOutputException;
use Hypervel\SdkGenerator\Generation\GeneratedSdk;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\SdkGenerator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_count_values;
use function array_map;
use function count;
use function is_dir;
use function is_file;
use function realpath;
use function sort;
use function sprintf;
use function str_starts_with;

class GenerateCommand extends Command
{
    /**
     * Adapt standalone generation and output ownership to console options.
     */
    public function __construct(private readonly SdkGenerator $generator, private readonly OutputManager $outputManager)
    {
        parent::__construct('generate');
    }

    /**
     * Describe the single generation command and its non-writing modes.
     */
    protected function configure(): void
    {
        $this->setDescription('Generate a Hypervel SDK from its PHP definition.')
            ->addArgument('definition', InputArgument::IS_ARRAY, 'sdk.php files or directories containing sdk.php')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate generation without replacing output')
            ->addOption('diff', null, InputOption::VALUE_NONE, 'Print unified differences before any replacement')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Exit with 1 when valid generated output differs')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Diagnose original operation IDs matching this pattern without writing');
    }

    /**
     * Prepare every target before replacing any tree, then clean all remaining stages.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $staged = [];
        $installed = [];
        $errors = [];
        $drift = false;

        try {
            $only = $input->getOption('only');
            $check = $input->getOption('check');

            if ($only !== null && $check) {
                throw new InvalidDefinitionException('--only cannot be combined with --check.');
            }

            $definitions = $this->definitions($input->getArgument('definition'));
            $this->ensureSeparateOutputs($definitions);
            $changes = [];

            foreach ($definitions as $definition) {
                $staged[] = $this->generator->generate($definition, $only);
            }

            foreach ($staged as $index => $sdk) {
                $changes[$index] = $this->outputManager->changes($sdk);
                $drift = $drift || $changes[$index] !== [];
                $this->summary($sdk, $changes[$index], $output);

                if ($input->getOption('diff')) {
                    foreach ($this->outputManager->diff($sdk, $changes[$index]) as $diff) {
                        $output->write($diff, options: OutputInterface::OUTPUT_RAW);
                    }
                }
            }

            if (! $check && ! $input->getOption('dry-run') && $only === null) {
                foreach ($staged as $index => $sdk) {
                    if ($this->outputManager->install($sdk, $changes[$index])) {
                        $installed[] = $sdk->package->output;
                        $output->writeln('Installed ' . $sdk->package->output, OutputInterface::OUTPUT_RAW);
                    }
                }
            }
        } catch (Throwable $exception) {
            $errors[] = $exception;
        }

        foreach ($staged as $sdk) {
            try {
                $this->outputManager->discard($sdk->stage);
            } catch (Throwable $exception) {
                $errors[] = $exception;
            }
        }

        if ($errors !== []) {
            $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

            foreach ($errors as $exception) {
                $errorOutput->writeln('Error: ' . $exception->getMessage(), OutputInterface::OUTPUT_RAW);

                if ($output->isVerbose()) {
                    $errorOutput->writeln($exception->getTraceAsString(), OutputInterface::OUTPUT_RAW);
                }
            }

            foreach ($installed as $path) {
                $errorOutput->writeln("Previously installed output remains valid: {$path}", OutputInterface::OUTPUT_RAW);
            }

            return self::INVALID;
        }

        return $input->getOption('check') && $drift ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Resolve and load definitions in canonical path order.
     *
     * @param list<string> $arguments
     * @return list<DefinitionConfiguration>
     */
    private function definitions(array $arguments): array
    {
        $paths = [];

        foreach ($arguments ?: ['sdk.php'] as $argument) {
            $path = realpath(is_dir($argument) ? $argument . '/sdk.php' : $argument);

            if ($path === false || ! is_file($path)) {
                throw new InvalidDefinitionException("SDK definition [{$argument}] must be a file or directory containing sdk.php.");
            }

            $paths[] = $path;
        }

        sort($paths, SORT_STRING);

        return array_map($this->generator->definition(...), $paths);
    }

    /**
     * Prevent one component's replacement from owning another target or component.
     *
     * @param list<DefinitionConfiguration> $definitions
     */
    private function ensureSeparateOutputs(array $definitions): void
    {
        foreach ($definitions as $index => $definition) {
            $target = $definition->package->output;

            foreach ($definitions as $otherIndex => $other) {
                if ($index === $otherIndex) {
                    continue;
                }

                $output = $other->package->output;
                $root = $other->package->root;

                if ($target === $output || str_starts_with($output, $target . '/')
                    || $root === $target || str_starts_with($root, $target . '/')) {
                    throw new UnsafeOutputException("SDK output [{$target}] overlaps another target or component [{$other->package->definition}].");
                }
            }
        }
    }

    /**
     * Report provenance, selection, byte changes and warnings without loading staged code.
     *
     * @param array<string, 'changed'|'created'|'deleted'> $changes
     */
    private function summary(GeneratedSdk $sdk, array $changes, OutputInterface $output): void
    {
        $counts = array_count_values($changes);
        $output->writeln(sprintf(
            '%s: %d selected, %d skipped; %d files; %d created, %d changed, %d deleted.',
            $sdk->package->definition,
            $sdk->selectedOperations,
            $sdk->skippedOperations,
            count($sdk->manifest->files),
            $counts['created'] ?? 0,
            $counts['changed'] ?? 0,
            $counts['deleted'] ?? 0,
        ), OutputInterface::OUTPUT_RAW);

        foreach ($sdk->manifest->sources() as $source) {
            $output->writeln("  {$source['key']}: OpenAPI {$source['openapiVersion']}, API {$source['apiVersion']}", OutputInterface::OUTPUT_RAW);
        }

        if ($sdk->only !== null) {
            $output->writeln('  Partial diagnosis: generation-wide unused-policy and naming checks did not run; no output will be installed.', OutputInterface::OUTPUT_RAW);
        }

        foreach ($sdk->warnings as $warning) {
            $output->writeln('  Warning: ' . $warning, OutputInterface::OUTPUT_RAW);
        }
    }
}
