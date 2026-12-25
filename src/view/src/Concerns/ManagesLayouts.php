<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\Contracts\View\View;
use Hypervel\Support\Str;
use Hypervel\View\RenderState;
use InvalidArgumentException;

use function array_key_exists;
use function array_pop;
use function hash;
use function ob_get_clean;
use function ob_start;
use function str_replace;

trait ManagesLayouts
{
    /**
     * The parent placeholder salt for the worker.
     */
    protected static ?string $parentPlaceholderSalt = null;

    /**
     * Start injecting content into a section.
     */
    public function startSection(string $section, string|View|null $content = null): void
    {
        if ($content === null) {
            if (ob_start()) {
                RenderState::current()->sectionStack[] = $section;
            }
        } else {
            // Coroutine contexts copy object references, so store immutable section content.
            $this->extendSection($section, $content instanceof View ? $content->render() : e($content));
        }
    }

    /**
     * Inject inline content into a section.
     */
    public function inject(string $section, string $content): void
    {
        $this->startSection($section, $content);
    }

    /**
     * Stop injecting content into a section and return its contents.
     */
    public function yieldSection(): string
    {
        if (empty(RenderState::existing()->sectionStack)) {
            return '';
        }

        return $this->yieldContent($this->stopSection());
    }

    /**
     * Stop injecting content into a section.
     *
     * @throws InvalidArgumentException
     */
    public function stopSection(bool $overwrite = false): string
    {
        $state = RenderState::existing();

        if (empty($state->sectionStack)) {
            throw new InvalidArgumentException('Cannot end a section without first starting one.');
        }

        $last = array_pop($state->sectionStack);

        if ($overwrite) {
            // @phpstan-ignore assign.propertyType (the buffer opened when the section started is still active)
            $state->sections[$last] = ob_get_clean();
        } else {
            // @phpstan-ignore argument.type (the buffer opened when the section started is still active)
            $this->extendSection($last, ob_get_clean());
        }

        return $last;
    }

    /**
     * Stop injecting content into a section and append it.
     *
     * @throws InvalidArgumentException
     */
    public function appendSection(): string
    {
        $state = RenderState::existing();

        if (empty($state->sectionStack)) {
            throw new InvalidArgumentException('Cannot end a section without first starting one.');
        }

        $last = array_pop($state->sectionStack);
        $state->sections[$last] ??= '';
        $state->sections[$last] .= ob_get_clean();

        return $last;
    }

    /**
     * Append content to a given section.
     */
    protected function extendSection(string $section, string $content): void
    {
        $state = RenderState::current();

        if (isset($state->sections[$section])) {
            $content = str_replace(static::parentPlaceholder($section), $content, $state->sections[$section]);
        }

        $state->sections[$section] = $content;
    }

    /**
     * Get the string contents of a section.
     */
    public function yieldContent(string $section, string|View $default = ''): string
    {
        $sectionContent = RenderState::existing()->sections[$section]
            ?? ($default instanceof View ? $default->render() : e($default));

        $sectionContent = str_replace('@@parent', '--parent--holder--', $sectionContent);

        return str_replace(
            '--parent--holder--',
            '@parent',
            str_replace(static::parentPlaceholder($section), '', $sectionContent)
        );
    }

    /**
     * Get the parent placeholder for the given section.
     */
    public static function parentPlaceholder(string $section = ''): string
    {
        // This pure value is cheaper to recompute than to retain in a worker-lived map.
        return '##parent-placeholder-' . hash('xxh128', static::parentPlaceholderSalt() . $section) . '##';
    }

    /**
     * Get the parent placeholder salt.
     */
    protected static function parentPlaceholderSalt(): string
    {
        return static::$parentPlaceholderSalt ??= Str::random(40);
    }

    /**
     * Check if section exists.
     */
    public function hasSection(string $name): bool
    {
        return array_key_exists($name, RenderState::existing()->sections ?? []);
    }

    /**
     * Check if section does not exist.
     */
    public function sectionMissing(string $name): bool
    {
        return ! $this->hasSection($name);
    }

    /**
     * Get the contents of a section.
     */
    public function getSection(string $name, ?string $default = null): mixed
    {
        return RenderState::existing()->sections[$name] ?? $default;
    }

    /**
     * Get the entire array of sections.
     *
     * @return array<string, string>
     */
    public function getSections(): array
    {
        return RenderState::existing()->sections ?? [];
    }

    /**
     * Flush all of the sections.
     */
    public function flushSections(): void
    {
        if ($state = RenderState::existing()) {
            $state->sections = [];
            $state->sectionStack = [];
        }
    }
}
