<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Console\View\TaskResult;

use function array_keys;
use function array_search;
use function array_unique;
use function count;
use function Hypervel\Prompts\select;
use function sprintf;

class ScheduleTestCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'schedule:test {--name= : The name of the scheduled command to run}';

    /**
     * The console command description.
     */
    protected string $description = 'Run a scheduled command';

    /**
     * Execute the console command.
     */
    public function handle(Schedule $schedule): int
    {
        $commands = $schedule->events();

        $name = $this->option('name');
        $prompt = $name === null;
        $commandNames = [];

        foreach ($commands as $event) {
            $eventName = $event->command ?? $event->getSummaryForDisplay();

            if ($prompt && ! $event instanceof CallbackEvent && ! $event->isSystem) {
                $eventName = 'php artisan ' . $eventName;
            }

            $commandNames[] = $eventName;
        }

        if ($prompt) {
            if ($commandNames === []) {
                $this->components->info('No scheduled commands have been defined.');

                return self::SUCCESS;
            }

            $index = $this->getSelectedCommandByIndex($commandNames);
        } else {
            $matches = array_keys($commandNames, $name, true);

            $matchCount = count($matches);
            if ($matchCount !== 1) {
                $this->components->error("Expected one matching scheduled task, found {$matchCount}.");

                return self::FAILURE;
            }

            $index = $matches[0];
        }

        $event = $commands[$index];

        $summary = $event->getSummaryForDisplay();

        $command = $event instanceof CallbackEvent
            ? $summary
            // @phpstan-ignore argument.type (only callback events have no command)
            : Event::normalizeCommand($event->command);

        if (! $event instanceof CallbackEvent && ! $event->isSystem) {
            $command = 'php artisan ' . $command;
        }

        $description = sprintf(
            'Running [%s]%s',
            $command,
            $event->runInBackground ? ' normally in background' : '',
        );

        $exitCode = null;
        $this->components->task($description, function () use ($event, &$exitCode): int {
            $event->run($this->hypervel);

            if ($event->wasSkippedDueToOverlapping()) {
                return TaskResult::Skipped->value;
            }

            $exitCode = $event->exitCode();

            return $exitCode === self::SUCCESS ? TaskResult::Success->value : TaskResult::Failure->value;
        });

        if (! $event instanceof CallbackEvent) {
            $this->components->bulletList([$event->getSummaryForDisplay()]);
        }

        $this->newLine();

        return $exitCode ?? self::SUCCESS;
    }

    /**
     * @param list<string> $commandNames
     */
    protected function getSelectedCommandByIndex(array $commandNames): int
    {
        if (count($commandNames) !== count(array_unique($commandNames))) {
            foreach ($commandNames as $index => $name) {
                $commandNames[$index] = "{$name} [{$index}]";
            }
        }

        // @phpstan-ignore return.type (the selected value is one of the offered names)
        return array_search(
            select('Which command would you like to run?', $commandNames),
            $commandNames,
            true,
        );
    }
}
