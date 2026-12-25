<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\View\RenderState;
use InvalidArgumentException;

use function array_pop;
use function array_reverse;
use function implode;
use function ob_get_clean;
use function ob_start;

trait ManagesStacks
{
    /**
     * Start injecting content into a push section.
     */
    public function startPush(string $section, string $content = ''): void
    {
        if ($content === '') {
            if (ob_start()) {
                RenderState::current()->pushStack[] = $section;
            }
        } else {
            $this->extendPush($section, $content);
        }
    }

    /**
     * Stop injecting content into a push section.
     *
     * @throws InvalidArgumentException
     */
    public function stopPush(): string
    {
        $state = RenderState::existing();

        if (empty($state->pushStack)) {
            throw new InvalidArgumentException('Cannot end a push stack without first starting one.');
        }

        $last = array_pop($state->pushStack);
        // @phpstan-ignore argument.type (the buffer opened when the push started is still active)
        $this->extendPush($last, ob_get_clean());

        return $last;
    }

    /**
     * Append content to a given push section.
     */
    protected function extendPush(string $section, string $content): void
    {
        $state = RenderState::current();
        $renderCount = $this->getRenderCount();

        if (isset($state->pushes[$section][$renderCount])) {
            $state->pushes[$section][$renderCount] .= $content;
        } else {
            $state->pushes[$section][$renderCount] = $content;
        }
    }

    /**
     * Start prepending content into a push section.
     */
    public function startPrepend(string $section, string $content = ''): void
    {
        if ($content === '') {
            if (ob_start()) {
                RenderState::current()->pushStack[] = $section;
            }
        } else {
            $this->extendPrepend($section, $content);
        }
    }

    /**
     * Stop prepending content into a push section.
     *
     * @throws InvalidArgumentException
     */
    public function stopPrepend(): string
    {
        $state = RenderState::existing();

        if (empty($state->pushStack)) {
            throw new InvalidArgumentException('Cannot end a prepend operation without first starting one.');
        }

        $last = array_pop($state->pushStack);
        // @phpstan-ignore argument.type (the buffer opened when the prepend started is still active)
        $this->extendPrepend($last, ob_get_clean());

        return $last;
    }

    /**
     * Prepend content to a given stack.
     */
    protected function extendPrepend(string $section, string $content): void
    {
        $state = RenderState::current();
        $renderCount = $this->getRenderCount();
        $state->prepends[$section][$renderCount] = $content . ($state->prepends[$section][$renderCount] ?? '');
    }

    /**
     * Get the string contents of a push section.
     */
    public function yieldPushContent(string $section, string $default = ''): string
    {
        $state = RenderState::existing();

        if (! isset($state->pushes[$section]) && ! isset($state->prepends[$section])) {
            return $default;
        }

        $output = '';

        if (isset($state->prepends[$section])) {
            $output .= implode('', array_reverse($state->prepends[$section]));
        }

        if (isset($state->pushes[$section])) {
            $output .= implode('', $state->pushes[$section]);
        }

        return $output;
    }

    /**
     * Determine if the given stack is empty.
     */
    public function isStackEmpty(string $section): bool
    {
        $state = RenderState::existing();

        return ! isset($state->pushes[$section]) && ! isset($state->prepends[$section]);
    }

    /**
     * Flush all of the stacks.
     */
    public function flushStacks(): void
    {
        if ($state = RenderState::existing()) {
            $state->pushes = [];
            $state->prepends = [];
            $state->pushStack = [];
        }
    }
}
