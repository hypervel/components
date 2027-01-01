<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Closure;
use Hypervel\Console\Command;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\Dispatcher;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use ReflectionFunction;
use Symfony\Component\Console\Output\OutputInterface;

use function array_map;
use function call_user_func;
use function count;
use function implode;
use function is_a;
use function is_array;
use function is_null;
use function is_object;
use function is_string;
use function str_contains;

class EventListCommand extends Command
{
    protected ?string $signature = 'event:list
                            {--event= : Filter the events by name}
                            {--listener= : Filter the events by listener name}
                            {--json : Output the events and listeners as JSON}';

    protected string $description = "List the application's events and listeners";

    /**
     * The events dispatcher resolver callback.
     */
    protected static ?Closure $eventsResolver = null;

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $events = $this->getEvents()->sortKeys();

        if ($events->isEmpty()) {
            if ($this->option('json')) {
                $this->output->writeln('[]');
            } else {
                $this->components->info("Your application doesn't have any events matching the given criteria.");
            }

            return;
        }

        if ($this->option('json')) {
            $this->displayJson($events);
        } else {
            $this->displayForCli($events);
        }
    }

    /**
     * Display events and their listeners in JSON.
     *
     * @param Collection<covariant string, list<array{listener: string, should_queue: bool}>> $events
     */
    protected function displayJson(Collection $events): void
    {
        $data = $events->map(fn (array $listeners, string $event): array => [
            'event' => $event,
            'should_broadcast' => $this->shouldBroadcast($event),
            'listeners' => $listeners,
        ])->values();

        $this->output->writeln($data->toJson(), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Display the events and their listeners for the CLI.
     *
     * @param Collection<covariant string, list<array{listener: string, should_queue: bool}>> $events
     */
    protected function displayForCli(Collection $events): void
    {
        $this->newLine();

        $events->each(function (array $listeners, string $event): void {
            $this->components->twoColumnDetail(
                $event . ($this->shouldBroadcast($event) ? ' <fg=bright-blue>(ShouldBroadcast)</>' : '')
            );
            $this->components->bulletList(array_map(
                static fn (array $listener): string => $listener['listener']
                    . ($listener['should_queue'] ? ' <fg=bright-blue>(ShouldQueue)</>' : ''),
                $listeners,
            ));
        });

        $this->newLine();
    }

    /**
     * Determine whether the event class is declared as a broadcast.
     */
    private function shouldBroadcast(string $event): bool
    {
        return is_a($event, ShouldBroadcast::class, true);
    }

    /**
     * Get all of the events and listeners configured for the application.
     *
     * @return Collection<covariant string, list<array{listener: string, should_queue: bool}>>
     */
    protected function getEvents(): Collection
    {
        $events = new Collection($this->getListenersOnDispatcher());
        $eventName = $this->optionString('event');

        return $eventName === null
            ? $events
            : $events->filter(fn (array $listeners, string $event): bool => str_contains($event, $eventName));
    }

    /**
     * Get the event / listeners from the dispatcher object.
     *
     * @return array<string, list<array{listener: string, should_queue: bool}>>
     */
    protected function getListenersOnDispatcher(): array
    {
        $events = [];
        $listenerFilter = $this->optionString('listener');

        foreach ($this->getRawListeners() as $event => $rawListeners) {
            foreach ($rawListeners as $rawListener) {
                // The dispatcher can queue only a listener registered by class name.
                $class = null;

                if (is_string($rawListener)) {
                    $listener = $rawListener;
                    [$class] = Str::parseCallback($rawListener);
                } elseif ($rawListener instanceof Closure) {
                    $listener = $this->stringifyClosure($rawListener);
                } elseif (is_object($rawListener)) {
                    $listener = $rawListener::class . '@__invoke';
                } elseif (is_array($rawListener) && count($rawListener) === 2) {
                    if (is_object($rawListener[0])) {
                        $listener = $rawListener[0]::class . '@' . $rawListener[1];
                    } else {
                        $listener = implode('@', $rawListener);
                        $class = $rawListener[0];
                    }
                } else {
                    continue;
                }

                if ($listenerFilter !== null && ! str_contains($listener, $listenerFilter)) {
                    continue;
                }

                $events[$event][] = [
                    'listener' => $listener,
                    'should_queue' => $class !== null && is_a($class, ShouldQueue::class, true),
                ];
            }
        }

        return $events;
    }

    /**
     * Get a displayable string representation of a Closure listener.
     */
    protected function stringifyClosure(Closure $rawListener): string
    {
        $reflection = new ReflectionFunction($rawListener);

        // Relative labels must not look absolute when console components normalize their output.
        $path = Str::replaceStart($this->hypervel->basePath() . DIRECTORY_SEPARATOR, '', $reflection->getFileName() ?: '');

        return 'Closure at: ' . $path . ':' . $reflection->getStartLine();
    }

    /**
     * Get the raw version of event listeners from the event dispatcher.
     *
     * @return array<string, array<int, array{class-string|object, string}|callable|string>>
     *
     * @throws BindingResolutionException
     */
    protected function getRawListeners(): array
    {
        return $this->getEventsDispatcher()->getRawListeners();
    }

    /**
     * Get the event dispatcher.
     *
     * @return Dispatcher
     *
     * @throws BindingResolutionException
     */
    public function getEventsDispatcher()
    {
        return is_null(self::$eventsResolver)
            ? $this->getHypervel()->make('events')
            : call_user_func(self::$eventsResolver);
    }

    /**
     * Set a callback that should be used when resolving the events dispatcher.
     *
     * The resolver persists in a static property for the worker lifetime
     * and affects every subsequent event:list run.
     */
    #[TestsOnly]
    public static function resolveEventsUsing(?Closure $resolver): void
    {
        static::$eventsResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$eventsResolver = null;
    }
}
