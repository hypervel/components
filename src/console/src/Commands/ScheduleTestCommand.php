<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use RuntimeException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_search;
use function array_unique;
use function count;
use function Hypervel\Prompts\select;
use function key;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function sprintf;
use function trim;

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
    public function handle(): void
    {
        $commands = $this->hypervel->make(Schedule::class)->events();

        $commandNames = [];

        foreach ($commands as $event) {
            $eventName = $event->command ?? $event->getSummaryForDisplay();

            if ($event->command !== null && ! $event instanceof CallbackEvent && ! $event->isSystem) {
                $eventName = 'php artisan ' . $eventName;
            }

            $commandNames[] = $eventName;
        }

        if (empty($commandNames)) {
            $this->components->info('No scheduled commands have been defined.');

            return;
        }

        if (! empty($name = $this->option('name'))) {
            $matches = array_filter($commandNames, function (string $commandName) use ($name): bool {
                return trim(preg_replace('/^php artisan /', '', $commandName) ?? throw new RuntimeException(preg_last_error_msg())) === $name;
            });

            if (count($matches) !== 1) {
                $this->components->info('No matching scheduled command found.');

                return;
            }

            $index = key($matches);
        } else {
            $index = $this->getSelectedCommandByIndex($commandNames);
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

        $this->components->task($description, fn () => $event->run($this->hypervel));

        if (! $event instanceof CallbackEvent) {
            $this->components->bulletList([$event->getSummaryForDisplay()]);
        }

        $this->newLine();
    }

    /**
     * Get the selected command name by index.
     *
     * @param array<int, string> $commandNames
     */
    protected function getSelectedCommandByIndex(array $commandNames): int
    {
        if (count($commandNames) !== count(array_unique($commandNames))) {
            // Some commands (likely closures) have the same name, append unique indexes to each one...
            $uniqueCommandNames = array_map(function (int $index, string $value): string {
                return "{$value} [{$index}]";
            }, array_keys($commandNames), $commandNames);

            $selectedCommand = select('Which command would you like to run?', $uniqueCommandNames);

            preg_match('/\[(\d+)\]/', $selectedCommand, $choice);

            // @phpstan-ignore offsetAccess.notFound (the selected value is one of the offered names)
            return (int) $choice[1];
        }
        // @phpstan-ignore return.type (the selected value is one of the offered names)
        return array_search(
            select('Which command would you like to run?', $commandNames),
            $commandNames
        );
    }
}
