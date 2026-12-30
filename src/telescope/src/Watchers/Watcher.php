<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Telescope\MasksFields;
use Hypervel\Telescope\Telescope;

use function implode;
use function is_array;
use function strtolower;

abstract class Watcher
{
    use MasksFields;

    /**
     * Create a new watcher instance.
     *
     * @param array<string, mixed> $options the configured watcher options
     */
    public function __construct(
        public array $options = []
    ) {
    }

    /**
     * Register the watcher.
     */
    abstract public function register(Application $app): void;

    /**
     * Set the watcher options.
     *
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @param array<array-key, array<array-key, null|string>|string> $headers
     * @return array<array-key, string>
     */
    protected function headers(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $name = strtolower((string) $name);
            if (isset(Telescope::$hiddenHeaders[$name])) {
                $result[$name] = Telescope::REDACTED_VALUE;
                continue;
            }

            $value = is_array($values) ? implode(', ', $values) : $values;
            $result[$name] = match ($name) {
                'location', 'referer', 'x-inertia-location', 'x-inertia-redirect' => self::hideQueryParameters($value),
                default => $value,
            };
        }

        return $result;
    }

    /**
     * @return null|array{data: array<array-key, mixed>, hidden: array<array-key, mixed>}
     */
    protected function facadeContext(): ?array
    {
        if (! ContextRepository::hasInstance()) {
            return null;
        }

        $repository = ContextRepository::getInstance();
        $data = $repository->all();
        $hidden = $repository->allHidden();

        if (! $data && ! $hidden) {
            return null;
        }

        return [
            'data' => self::hideParameters($data),
            'hidden' => self::hideParameters($hidden),
        ];
    }
}
