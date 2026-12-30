<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components;

use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\TaskResult;
use InvalidArgumentException;
use Stringable;
use Symfony\Component\Console\Output\OutputInterface;

use function class_exists;
use function sprintf;
use function ucfirst;

/**
 * @method void alert(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method mixed ask(string $question, ?string $default = null, bool $multiline = false)
 * @method mixed askWithCompletion(string $question, callable|iterable<mixed, string> $choices, ?string $default = null)
 * @method void bulletList(array<array-key, string> $elements, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method mixed choice(string $question, array<array-key, string> $choices, string|int|float|bool|null $default = null, ?int $attempts = null, bool $multiple = false)
 * @method bool confirm(string $question, bool $default = false)
 * @method void info(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method void success(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method void error(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method void line(string $style, string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method mixed secret(string $question, bool $fallback = true)
 * @method void task(string $description, null|callable():(TaskResult|bool|void) $task = null, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method void twoColumnDetail(Stringable|string|int|float $first, Stringable|string|int|float|bool|null $second = null, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 * @method void warn(string $string, int $verbosity = OutputInterface::VERBOSITY_NORMAL)
 */
class Factory
{
    /**
     * Create a new factory instance.
     */
    public function __construct(
        protected OutputStyle $output,
    ) {
    }

    /**
     * Dynamically handle calls into the component instance.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws InvalidArgumentException
     */
    public function __call(string $method, array $parameters): mixed
    {
        $component = '\Hypervel\Console\View\Components\\' . ucfirst($method);

        if (! class_exists($component)) {
            throw new InvalidArgumentException(sprintf(
                'Console component [%s] not found.',
                $method
            ));
        }

        // @phpstan-ignore method.notFound (console components define render)
        return (new $component($this->output))->render(...$parameters);
    }
}
