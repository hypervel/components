<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Foundation\Support\Providers\EventServiceProvider;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_merge;
use function get_class;
use function is_string;
use function octdec;
use function var_export;

#[AsCommand(name: 'event:cache')]
class EventCacheCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'event:cache';

    /**
     * The console command description.
     */
    protected string $description = "Discover and cache the application's events and listeners";

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $files = $this->hypervel->make('files');
        $cachePath = $this->hypervel->getCachedEventsPath();
        $contents = '<?php return ' . var_export($this->getEvents(), true) . ';';
        $mode = null;

        if ($files->exists($cachePath)) {
            $permissions = $files->chmod($cachePath);

            if (! is_string($permissions)) {
                throw new RuntimeException("Unable to determine permissions for [{$cachePath}].");
            }

            $mode = octdec($permissions);
        }

        $files->replace($cachePath, $contents, $mode);

        $this->components->info('Events cached successfully.');
    }

    /**
     * Get all of the events and listeners configured for the application.
     *
     * @return array<class-string<EventServiceProvider>, array<array-key, array<int, string>>>
     */
    protected function getEvents(): array
    {
        $events = [];

        foreach ($this->hypervel->getProviders(EventServiceProvider::class) as $provider) {
            $providerEvents = $provider->shouldDiscoverEvents() ? $provider->discoverEvents() : [];

            // array_merge_recursive() renumbers numeric event names, so merge each event's listeners by key.
            foreach ($provider->listens() as $event => $listeners) {
                $providerEvents[$event] = array_merge($providerEvents[$event] ?? [], $listeners);
            }

            $events[get_class($provider)] = $providerEvents;
        }

        return $events;
    }
}
