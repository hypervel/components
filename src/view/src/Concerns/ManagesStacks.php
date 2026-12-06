<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\Context\CoroutineContext;
use InvalidArgumentException;

use function array_pop;
use function array_reverse;
use function implode;
use function ob_get_clean;
use function ob_start;

trait ManagesStacks
{
    /**
     * Context key for finished, captured push sections.
     */
    protected const string PUSHES_CONTEXT_KEY = '__view.pushes';

    /**
     * Context key for finished, captured prepend sections.
     */
    protected const string PREPENDS_CONTEXT_KEY = '__view.prepends';

    /**
     * Context key for the stack of in-progress push sections.
     */
    protected const string PUSH_STACK_CONTEXT_KEY = '__view.push_stack';

    /**
     * Start injecting content into a push section.
     */
    public function startPush(string $section, string $content = ''): void
    {
        if ($content === '') {
            if (ob_start()) {
                $this->pushStack($section);
            }
        } else {
            $this->extendPush($section, $content);
        }
    }

    protected function pushStack(string $section): void
    {
        $pushStack = CoroutineContext::get(static::PUSH_STACK_CONTEXT_KEY, []);
        $pushStack[] = $section;
        CoroutineContext::set(static::PUSH_STACK_CONTEXT_KEY, $pushStack);
    }

    private function popStack(): ?string
    {
        $pushStack = CoroutineContext::get(static::PUSH_STACK_CONTEXT_KEY, []);
        $last = array_pop($pushStack);
        CoroutineContext::set(static::PUSH_STACK_CONTEXT_KEY, $pushStack);

        return $last;
    }

    /**
     * Stop injecting content into a push section.
     *
     * @throws InvalidArgumentException
     */
    public function stopPush(): string
    {
        $last = $this->popStack();

        if ($last === null) {
            throw new InvalidArgumentException('Cannot end a push stack without first starting one.');
        }

        return tap($last, function ($last) {
            $this->extendPush($last, ob_get_clean());
        });
    }

    /**
     * Append content to a given push section.
     */
    protected function extendPush(string $section, string $content): void
    {
        $pushes = CoroutineContext::get(static::PUSHES_CONTEXT_KEY, []);

        if (! isset($pushes[$section])) {
            $pushes[$section] = [];
        }

        $renderCount = $this->getRenderCount();

        if (! isset($pushes[$section][$renderCount])) {
            $pushes[$section][$renderCount] = $content;
        } else {
            $pushes[$section][$renderCount] .= $content;
        }

        CoroutineContext::set(static::PUSHES_CONTEXT_KEY, $pushes);
    }

    /**
     * Start prepending content into a push section.
     */
    public function startPrepend(string $section, string $content = ''): void
    {
        if ($content === '') {
            if (ob_start()) {
                $this->pushStack($section);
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
        $last = $this->popStack();

        if ($last === null) {
            throw new InvalidArgumentException('Cannot end a prepend operation without first starting one.');
        }

        return tap($last, function ($last) {
            $this->extendPrepend($last, ob_get_clean());
        });
    }

    /**
     * Prepend content to a given stack.
     */
    protected function extendPrepend(string $section, string $content): void
    {
        $prepends = CoroutineContext::get(static::PREPENDS_CONTEXT_KEY, []);

        if (! isset($prepends[$section])) {
            $prepends[$section] = [];
        }

        $renderCount = $this->getRenderCount();

        if (! isset($prepends[$section][$renderCount])) {
            $prepends[$section][$renderCount] = $content;
        } else {
            $prepends[$section][$renderCount] = $content . $prepends[$section][$renderCount];
        }

        CoroutineContext::set(static::PREPENDS_CONTEXT_KEY, $prepends);
    }

    /**
     * Get the string contents of a push section.
     */
    public function yieldPushContent(string $section, string $default = ''): string
    {
        $pushes = CoroutineContext::get(static::PUSHES_CONTEXT_KEY, []);
        $prepends = CoroutineContext::get(static::PREPENDS_CONTEXT_KEY, []);

        // Check the stacks already read here; isStackEmpty() would read both from the context again.
        if (! isset($pushes[$section]) && ! isset($prepends[$section])) {
            return $default;
        }

        $output = '';

        if (isset($prepends[$section])) {
            $output .= implode('', array_reverse($prepends[$section]));
        }

        if (isset($pushes[$section])) {
            $output .= implode('', $pushes[$section]);
        }

        return $output;
    }

    /**
     * Determine if the given stack is empty.
     */
    public function isStackEmpty(string $section): bool
    {
        $pushes = CoroutineContext::get(static::PUSHES_CONTEXT_KEY, []);
        $prepends = CoroutineContext::get(static::PREPENDS_CONTEXT_KEY, []);

        return ! isset($pushes[$section]) && ! isset($prepends[$section]);
    }

    /**
     * Flush all of the stacks.
     */
    public function flushStacks(): void
    {
        CoroutineContext::set(static::PUSHES_CONTEXT_KEY, []);
        CoroutineContext::set(static::PREPENDS_CONTEXT_KEY, []);
        CoroutineContext::set(static::PUSH_STACK_CONTEXT_KEY, []);
    }
}
