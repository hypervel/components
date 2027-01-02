<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Events;

use Hypervel\Contracts\Events\ShouldBeDiscovered;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\ClassDiscovery;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Reflector;
use Hypervel\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;

use function array_map;
use function array_unique;
use function is_dir;
use function is_iterable;
use function is_string;
use function is_subclass_of;

final class DiscoverEvents
{
    public private(set) bool $enabled = true;

    /** @var list<string> */
    private array $paths = [];

    /** @var list<string> */
    private array $addedPaths = [];

    public function __construct(private readonly Application $app, private readonly ClassDiscovery $classes)
    {
    }

    /**
     * Changes after boot do not affect registered listeners.
     *
     * @param bool|iterable<int, string> $discover
     */
    #[BootOnly]
    public function configure(bool|iterable $discover): void
    {
        $this->enabled = $discover !== false;
        if (is_iterable($discover)) {
            $this->paths = [];
            $this->addedPaths = [];
            foreach ($discover as $path) {
                $this->paths[] = $path;
            }
        }
    }

    /**
     * Changes after boot do not affect registered listeners.
     *
     * @param iterable<int, string>|string $paths
     */
    #[BootOnly]
    public function addPaths(iterable|string $paths): void
    {
        foreach (is_string($paths) ? [$paths] : $paths as $path) {
            $this->addedPaths[] = $path;
        }
    }

    /** @return list<string> */
    public function paths(): array
    {
        $paths = [
            ...($this->paths ?: [$this->app->path('Listeners')]),
            ...$this->addedPaths,
        ];

        foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
            if (is_dir($path = $module->sourcePath('Listeners'))) {
                $paths[] = $path;
            }
        }

        return \array_values(array_unique($paths));
    }

    /**
     * @param array<int, string>|string $listenerPath
     * @return array<string, list<string>>
     */
    public function within(array|string $listenerPath): array
    {
        if ($listenerPath === []) {
            return [];
        }

        $files = Finder::create()->files()->name('*.php')->in($listenerPath);
        $events = [];
        foreach ($this->classes->classes($files, $this->app->make(ModuleRegistry::class)) as $class) {
            $listener = new ReflectionClass($class);
            if (! $listener->isInstantiable()) {
                continue;
            }

            $listenerClass = $listener->getName();

            if (is_subclass_of($listenerClass, ShouldBeDiscovered::class)
                && $listenerClass::shouldBeDiscovered() === false) {
                continue;
            }

            foreach ($listener->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ((! Str::is('handle*', $method->name) && ! Str::is('__invoke', $method->name))
                    || ! isset($method->getParameters()[0])) {
                    continue;
                }

                $handler = $listenerClass . '@' . $method->name;
                foreach (Reflector::getParameterClassNames($method->getParameters()[0]) as $event) {
                    $events[$event][$handler] = $handler;
                }
            }
        }

        return array_map(array_values(...), $events);
    }
}
