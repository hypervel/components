<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\Factory;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function filter_var;
use function implode;
use function json_decode;
use function json_encode;
use function str_replace;
use function stream_get_contents;

#[AsCommand(name: 'jmespath:search')]
class SearchCommand extends Command
{
    /**
     * Encode output as readable JSON that keeps whole floats and text unescaped.
     */
    protected const int JSON_FLAGS = JSON_PRETTY_PRINT
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'jmespath:search
                {expression : The JMESPath expression}
                {--file= : Read the JSON from a file instead of standard input}
                {--associative : Decode JSON objects as PHP arrays}
                {--work-units= : The work budget for the search}
                {--ast : Write the parsed expression to standard error}';

    /**
     * The console command description.
     */
    protected string $description = 'Search JSON with a JMESPath expression';

    /**
     * Execute the console command.
     */
    public function handle(Factory $jmespath, Filesystem $files, Repository $config): int
    {
        $source = $this->argument('expression');
        $associative = $this->option('associative');

        try {
            $expression = $jmespath->compile($source, associative: $associative);
        } catch (InvalidExpressionException $exception) {
            $syntaxError = $exception->getPrevious();

            return $this->writeError($syntaxError instanceof SyntaxErrorException
                ? $syntaxError->getMessage()
                : implode(PHP_EOL, str_replace(':attribute', 'given', $exception->messages())));
        }

        $workUnits = $this->option('work-units');
        if ($workUnits === null) {
            $workUnits = $config->integer('jmespath.work_units');
        } else {
            $workUnits = filter_var($workUnits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($workUnits === false) {
                return $this->writeError('--work-units must be a non-negative integer.');
            }
        }

        try {
            if ($this->option('ast')) {
                $this->output->getErrorStyle()->writeln(
                    json_encode($expression->ast, self::JSON_FLAGS),
                    OutputInterface::OUTPUT_RAW,
                );
            }

            $data = json_decode($this->readInput($files), $associative, flags: JSON_THROW_ON_ERROR);
        } catch (FileNotFoundException|JsonException|RuntimeException $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $this->writeError($exception->getMessage());
        }

        if ($associative && Expression::hasIntegerKeyedMap($data)) {
            return $this->writeError('This JSON object cannot be represented as an associative array. Run without --associative.');
        }

        try {
            $result = $expression->search($data, $workUnits);
        } catch (EvaluationException $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $this->writeError($exception->getMessage());
        }

        try {
            $json = json_encode($result, self::JSON_FLAGS);
        } catch (JsonException $exception) {
            return $this->writeError($exception->getMessage());
        }

        $this->output->writeln($json, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    /**
     * Read the JSON from the given file or standard input.
     */
    protected function readInput(Filesystem $files): string
    {
        $file = $this->option('file');

        if ($file !== null) {
            return $files->get($file);
        }

        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
        $contents = stream_get_contents($stream ?? STDIN);

        if ($contents === false) {
            throw new RuntimeException('Unable to read standard input.');
        }

        return $contents;
    }

    /**
     * Write an error to standard error, keeping standard output for results.
     */
    protected function writeError(string $message): int
    {
        $this->output->getErrorStyle()->writeln($message, OutputInterface::OUTPUT_RAW);

        return self::FAILURE;
    }
}
