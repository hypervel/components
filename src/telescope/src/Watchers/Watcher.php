<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\Redactor;
use Hypervel\Telescope\ExtractTags;

abstract class Watcher
{
    protected readonly ExtractTags $extractTags;

    /**
     * Create a new watcher instance.
     *
     * @param array<string, mixed> $options the configured watcher options
     */
    public function __construct(
        protected readonly Redactor $redactor,
        public array $options = [],
    ) {
        $this->extractTags = new ExtractTags($redactor);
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

    /** @return null|array{data: array<array-key, mixed>} */
    protected function facadeContext(): ?array
    {
        if (! ContextRepository::hasInstance() || ($data = ContextRepository::getInstance()->all()) === []) {
            return null;
        }

        return ['data' => $this->redactor->fields($data)];
    }
}
