<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\View\TaskResult;
use Hypervel\Support\InteractsWithTime;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function max;
use function mb_strwidth;
use function microtime;
use function min;
use function preg_replace;
use function str_repeat;
use function Termwind\terminal;

class Task extends Component
{
    use InteractsWithTime;

    /**
     * Render the component using the given arguments.
     *
     * @param null|(callable(): mixed) $task
     *
     * @throws Throwable
     */
    public function render(string $description, ?callable $task = null, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        $description = $this->mutate($description, [
            Mutators\EnsureDynamicContentIsHighlighted::class,
            Mutators\EnsureNoPunctuation::class,
            Mutators\EnsureRelativePaths::class,
        ]);

        $descriptionWidth = mb_strwidth(preg_replace('/\<[\w=#\/\;,:.&,%?]+\>|\e\[\d+m/', '$1', $description) ?? '');

        // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
        $this->output->write("  {$description} ", false, $verbosity);

        $startTime = microtime(true);

        $result = TaskResult::Failure->value;

        try {
            $result = ($task ?: fn () => TaskResult::Success->value)();
        } catch (Throwable $e) {
            throw $e;
        } finally {
            $runTime = $task
                ? (' ' . $this->runTimeForHumans($startTime))
                : '';

            $runTimeWidth = mb_strwidth($runTime);
            $width = min(terminal()->width(), 150);
            $dots = max($width - $descriptionWidth - $runTimeWidth - 10, 0);

            // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
            $this->output->write(str_repeat('<fg=gray>.</>', $dots), false, $verbosity);
            // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
            $this->output->write("<fg=gray>{$runTime}</>", false, $verbosity);

            $this->output->writeln(
                match ($result) {
                    TaskResult::Failure->value => ' <fg=red;options=bold>FAIL</>',
                    TaskResult::Skipped->value => ' <fg=yellow;options=bold>SKIPPED</>',
                    default => ' <fg=green;options=bold>DONE</>'
                },
                // @phpstan-ignore argument.type (the level is one of Symfony's verbosity constants)
                $verbosity,
            );
        }
    }
}
