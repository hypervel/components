<?php

declare(strict_types=1);

namespace Hypervel\Console\Commands;

use Closure;
use Cron\CronExpression;
use DateTimeZone;
use Exception;
use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;

use function array_map;
use function call_user_func;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function max;
use function preg_replace;
use function preg_split;
use function sprintf;
use function str_pad;
use function str_repeat;

class ScheduleListCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'schedule:list
        {--timezone= : The timezone that times should be displayed in}
        {--environment=* : Display the tasks scheduled to run on this environment}
        {--next : Sort the listed tasks by their next due date}
        {--json : Output the scheduled tasks as JSON}
    ';

    /**
     * The console command description.
     */
    protected string $description = 'List all scheduled tasks';

    /**
     * The terminal width resolver callback.
     */
    protected static ?Closure $terminalWidthResolver = null;

    public function __construct(
        protected Schedule $schedule
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @throws Exception
     */
    public function handle(): void
    {
        $environments = Arr::wrap($this->option('environment'));

        $events = new Collection(
            empty($environments)
                ? $this->schedule->events()
                // @phpstan-ignore argument.type (the option holds environment names)
                : $this->schedule->eventsForEnvironments($environments)
        );

        if ($events->isEmpty()) {
            if ($this->option('json')) {
                $this->output->writeln('[]');
            } else {
                $this->components->info('No scheduled tasks have been defined.');
            }

            return;
        }

        $timezone = new DateTimeZone($this->option('timezone') ?? config()->string('app.timezone'));

        $events = $this->sortEvents($events, $timezone);

        $this->display($events, $timezone);
    }

    /**
     * Render the scheduled tasks information as JSON.
     *
     * @param Collection<int, Event> $events
     */
    protected function displayJson(Collection $events, DateTimeZone $timezone): void
    {
        // Formatting would strip console style tags, and backslashes before < or >, from shell commands.
        $this->output->writeln($events->map(function ($event) use ($timezone) {
            $expressionTimezone = $this->getExpressionTimezone($event);

            $timezone = $this->option('timezone') === null
                ? new DateTimeZone($expressionTimezone)
                : $timezone;

            $nextDueDate = $this->getNextDueDateForEvent($event, $timezone);

            $command = $event->command ?? '';

            if (! $this->output->isVerbose()) {
                $command = Event::normalizeCommand($command);
            }

            if ($event instanceof CallbackEvent) {
                $command = $event->getSummaryForDisplay();

                if (in_array($command, ['Closure', 'Callback'])) {
                    $command = 'Closure at: ' . $this->getClosureLocation($event);
                }
            } elseif (! $event->isSystem) {
                $command = 'php artisan ' . $command;
            }

            return [
                'expression' => $event->expression,
                'command' => $command,
                'description' => $event->description ?? null,
                'next_due_date' => $nextDueDate->format('Y-m-d H:i:s P'),
                'next_due_date_human' => $nextDueDate->diffForHumans(),
                'timezone' => $timezone->getName(),
                'expression_timezone' => $expressionTimezone,
                'has_mutex' => $event->withoutOverlapping && $event->mutex->exists($event),
                'repeat_seconds' => $event->isRepeatable() ? $event->repeatSeconds : null,
                'environments' => $event->environments,
                'on_one_server' => $event->onOneServer,
            ];
        })->values()->toJson(), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Render the scheduled tasks information formatted for the CLI.
     *
     * @param Collection<int, Event> $events
     */
    protected function displayForCli(Collection $events, DateTimeZone $timezone): void
    {
        $terminalWidth = self::getTerminalWidth();

        $expressionSpacing = $this->getCronExpressionSpacing($events);

        $repeatExpressionSpacing = $this->getRepeatExpressionSpacing($events);

        $events = $events->map(function ($event) use ($terminalWidth, $expressionSpacing, $repeatExpressionSpacing, $timezone) {
            return $this->listEvent($event, $terminalWidth, $expressionSpacing, $repeatExpressionSpacing, $timezone);
        });

        foreach ($events->flatten()->filter()->prepend('')->push('')->toArray() as $line) {
            $this->line($line);
        }
    }

    /**
     * Get the spacing to be used on each event row.
     *
     * @param Collection<int, Event> $events
     * @return array<int, int>
     */
    private function getCronExpressionSpacing(Collection $events): array
    {
        // @phpstan-ignore argument.type (preg_split with this fixed pattern returns a list)
        $rows = $events->map(fn ($event) => array_map(mb_strlen(...), preg_split('/\s+/', $event->expression)));

        return (new Collection($rows[0] ?? []))->keys()->map(fn ($key) => $rows->max($key))->all();
    }

    /**
     * Get the spacing to be used on each event row.
     *
     * @param Collection<int, Event> $events
     */
    private function getRepeatExpressionSpacing(Collection $events): int
    {
        $spacing = 0;

        foreach ($events as $event) {
            $spacing = max($spacing, \mb_strlen($this->getRepeatExpression($event)));
        }

        return $spacing;
    }

    /**
     * List the given event in the console.
     *
     * @param array<int, int> $expressionSpacing
     * @return array{string, string}
     */
    private function listEvent(Event $event, int $terminalWidth, array $expressionSpacing, int $repeatExpressionSpacing, DateTimeZone $timezone): array
    {
        $expression = $this->formatCronExpression($event->expression, $expressionSpacing);

        if (($expressionTimezone = $this->getExpressionTimezone($event)) !== $timezone->getName()) {
            $expression .= " ({$expressionTimezone})";
        }

        $repeatExpression = str_pad($this->getRepeatExpression($event), $repeatExpressionSpacing);

        $command = $event->command ?? '';

        $description = $event->description ?? '';

        if (! $this->output->isVerbose()) {
            $command = Event::normalizeCommand($command);
        }

        if ($event instanceof CallbackEvent) {
            $command = $event->getSummaryForDisplay();

            if (in_array($command, ['Closure', 'Callback'])) {
                $command = 'Closure at: ' . $this->getClosureLocation($event);
            }
        } elseif (! $event->isSystem) {
            $command = 'php artisan ' . $command;
        }

        $command = \mb_strlen($command) > 1 ? "{$command} " : '';

        $nextDueDateLabel = 'Next Due:';

        $nextDueDate = $this->getNextDueDateForEvent($event, $timezone);

        $nextDueDate = $this->output->isVerbose()
            ? $nextDueDate->format('Y-m-d H:i:s P')
            : $nextDueDate->diffForHumans();

        $hasMutex = $event->withoutOverlapping && $event->mutex->exists($event) ? 'Has Mutex › ' : '';

        $dots = str_repeat('.', max(
            $terminalWidth - \mb_strlen($expression . $repeatExpression . $command . $nextDueDateLabel . $nextDueDate . $hasMutex) - 8,
            0
        ));

        // Highlight the parameters...
        $command = preg_replace('#(php artisan [\w\-:]+) (.+)#', '$1 <fg=yellow;options=bold>$2</>', $command);

        return [sprintf(
            '  <fg=yellow>%s</> <fg=#6C7280>%s</> %s<fg=#6C7280>%s %s%s %s</>',
            $expression,
            $repeatExpression,
            $command,
            $dots,
            $hasMutex,
            $nextDueDateLabel,
            $nextDueDate
        ), $this->output->isVerbose() && \mb_strlen($description) > 1 ? sprintf(
            '  <fg=#6C7280>%s%s %s</>',
            str_repeat(' ', \mb_strlen($expression) + 2),
            '⇁',
            $description
        ) : ''];
    }

    /**
     * Get the repeat expression for an event.
     */
    private function getRepeatExpression(Event $event): string
    {
        return $event->isRepeatable() ? "{$event->repeatSeconds}s " : '';
    }

    /**
     * Sort the events by due date if option set.
     *
     * @param Collection<int, Event> $events
     * @return Collection<int, Event>
     */
    private function sortEvents(Collection $events, DateTimeZone $timezone): Collection
    {
        return $this->option('next')
            ? $events->sortBy(fn ($event) => $this->getNextDueDateForEvent($event, $timezone))
            : $events;
    }

    /**
     * Render the scheduled tasks information.
     *
     * @param Collection<int, Event> $events
     */
    protected function display(Collection $events, DateTimeZone $timezone): void
    {
        $this->option('json') ? $this->displayJson($events, $timezone) : $this->displayForCli($events, $timezone);
    }

    /**
     * Get the next due date for an event.
     */
    private function getNextDueDateForEvent(Event $event, DateTimeZone $timezone): CarbonImmutable
    {
        $expressionTimezone = $this->getExpressionTimezone($event);

        $nextDueDate = CarbonImmutable::instance(
            (new CronExpression($event->expression))
                ->getNextRunDate(CarbonImmutable::now()->setTimezone($expressionTimezone))
                ->setTimezone($timezone)
        );

        if (! $event->isRepeatable()) {
            return $nextDueDate;
        }

        $previousDueDate = CarbonImmutable::instance(
            (new CronExpression($event->expression))
                ->getPreviousRunDate(CarbonImmutable::now()->setTimezone($expressionTimezone), allowCurrentDate: true)
                ->setTimezone($timezone)
        );

        $now = CarbonImmutable::now()->setTimezone($expressionTimezone);

        if (! $now->startOfMinute()->eq($previousDueDate)) {
            return $nextDueDate;
        }

        return $now
            ->endOfSecond()
            ->ceilSeconds($event->repeatSeconds)
            ->setTimezone($timezone);
    }

    /**
     * Get the timezone in which the raw cron expression is evaluated.
     *
     * A static timezone conversion cannot preserve every combination of cron
     * syntax, month boundaries and daylight-saving transitions, so the expression
     * remains in its real evaluation timezone.
     */
    private function getExpressionTimezone(Event $event): string
    {
        if ($event->timezone instanceof DateTimeZone) {
            return $event->timezone->getName();
        }

        return $event->timezone ?? config()->string('app.timezone');
    }

    /**
     * Format the cron expression based on the spacing provided.
     *
     * @param array<int, int> $spacing
     */
    private function formatCronExpression(string $expression, array $spacing): string
    {
        $expressions = preg_split('/\s+/', $expression);

        return (new Collection($spacing))
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (preg_split with this fixed pattern returns a list)
            ->map(fn ($length, $index) => str_pad($expressions[$index], $length))
            ->implode(' ');
    }

    /**
     * Get the file and line number for the event closure.
     */
    private function getClosureLocation(CallbackEvent $event): string
    {
        $callback = (new ReflectionClass($event))->getProperty('callback')->getValue($event);

        if ($callback instanceof Closure) {
            $function = new ReflectionFunction($callback);

            return sprintf(
                '%s:%s',
                Str::replaceStart($this->hypervel->basePath() . DIRECTORY_SEPARATOR, '', $function->getFileName() ?: ''),
                $function->getStartLine()
            );
        }

        if (is_string($callback)) {
            return $callback;
        }

        if (is_array($callback)) {
            $className = is_string($callback[0]) ? $callback[0] : $callback[0]::class;

            return sprintf('%s::%s', $className, $callback[1]);
        }

        return sprintf('%s::__invoke', $callback::class);
    }

    /**
     * Get the terminal width.
     */
    public static function getTerminalWidth(): int
    {
        return is_null(static::$terminalWidthResolver)
            ? (new Terminal)->getWidth()
            : call_user_func(static::$terminalWidthResolver);
    }

    /**
     * Set a callback that should be used when resolving the terminal width.
     *
     * The resolver persists in a static property for the worker lifetime
     * and affects every subsequent schedule:list render.
     */
    #[TestsOnly]
    public static function resolveTerminalWidthUsing(?Closure $resolver): void
    {
        static::$terminalWidthResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$terminalWidthResolver = null;
    }
}
