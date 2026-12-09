<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Hypervel\Console\Command;
use Hypervel\Console\View\Components\TwoColumnDetail;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Database\Console\Seeds\WithoutModelEvents;
use Hypervel\Support\Arr;
use InvalidArgumentException;

use function get_class;
use function in_array;
use function method_exists;
use function microtime;
use function number_format;

abstract class Seeder implements Transient
{
    /**
     * The container instance.
     */
    protected Container $container;

    /**
     * The console command instance.
     */
    protected Command $command;

    /**
     * Seeders that have been called at least one time.
     *
     * @var array<int, class-string>
     */
    protected array $called = [];

    /**
     * The root seeder while this instance is running as a child.
     */
    private ?Seeder $root = null;

    /**
     * Run the given seeder class.
     *
     * @param array<int, class-string<Seeder>>|class-string<Seeder> $class
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function call(array|string $class, bool $silent = false, array $parameters = []): static
    {
        $classes = Arr::wrap($class);

        foreach ($classes as $class) {
            $seeder = $this->resolve($class);

            $name = get_class($seeder);

            if ($silent === false && isset($this->command)) {
                (new TwoColumnDetail($this->command->getOutput()))
                    ->render($name, '<fg=yellow;options=bold>RUNNING</>');
            }

            $startTime = microtime(true);
            $root = $this->root ?? $this;
            $previousRoot = $seeder->root;
            $seeder->root = $root;

            try {
                $seeder->__invoke($parameters);
            } finally {
                // Restore the previous root so a re-entered shared seeder keeps its outer attachment
                // and a later root invocation resets its own registry.
                $seeder->root = $previousRoot;
            }

            if ($silent === false && isset($this->command)) {
                $runTime = number_format((microtime(true) - $startTime) * 1000);

                (new TwoColumnDetail($this->command->getOutput()))
                    ->render($name, "<fg=gray>{$runTime} ms</> <fg=green;options=bold>DONE</>");

                $this->command->getOutput()->writeln('');
            }

            $root->called[] = $class;
        }

        return $this;
    }

    /**
     * Run the given seeder class.
     *
     * @param array<int, class-string<Seeder>>|class-string<Seeder> $class
     * @param array<array-key, mixed> $parameters
     */
    public function callWith(array|string $class, array $parameters = []): static
    {
        return $this->call($class, false, $parameters);
    }

    /**
     * Silently run the given seeder class.
     *
     * @param array<int, class-string<Seeder>>|class-string<Seeder> $class
     * @param array<array-key, mixed> $parameters
     */
    public function callSilent(array|string $class, array $parameters = []): static
    {
        return $this->call($class, true, $parameters);
    }

    /**
     * Run the given seeder class once.
     *
     * @param array<int, class-string<Seeder>>|class-string<Seeder> $class
     * @param array<array-key, mixed> $parameters
     */
    public function callOnce(array|string $class, bool $silent = false, array $parameters = []): static
    {
        $classes = Arr::wrap($class);

        foreach ($classes as $class) {
            if (in_array($class, ($this->root ?? $this)->called, true)) {
                continue;
            }

            $this->call($class, $silent, $parameters);
        }

        return $this;
    }

    /**
     * Resolve an instance of the given seeder class.
     *
     * @param class-string<Seeder> $class
     */
    protected function resolve(string $class): Seeder
    {
        if (isset($this->container)) {
            $instance = $this->container->make($class);

            $instance->setContainer($this->container);
        } else {
            $instance = new $class;
        }

        if (isset($this->command)) {
            $instance->setCommand($this->command);
        }

        return $instance;
    }

    /**
     * Set the IoC container instance.
     *
     * @return $this
     */
    public function setContainer(Container $container): static
    {
        $this->container = $container;

        return $this;
    }

    /**
     * Set the console command instance.
     *
     * @return $this
     */
    public function setCommand(Command $command): static
    {
        $this->command = $command;

        return $this;
    }

    /**
     * Run the database seeds.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws InvalidArgumentException
     */
    public function __invoke(array $parameters = []): mixed
    {
        if ($this->root === null) {
            $this->called = [];
        }

        if (! method_exists($this, 'run')) {
            throw new InvalidArgumentException('Method [run] missing from ' . get_class($this));
        }

        $callback = fn () => isset($this->container)
            ? $this->container->call([$this, 'run'], $parameters)
            : $this->run(...$parameters);

        if (isset(class_uses_recursive(static::class)[WithoutModelEvents::class])) {
            // @phpstan-ignore method.notFound (method provided by WithoutModelEvents trait when used)
            $callback = $this->withoutModelEvents($callback);
        }

        return $callback();
    }
}
