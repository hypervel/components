<?php

declare(strict_types=1);

namespace Hypervel\View;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\ReplicableContext;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View as ViewContract;
use stdClass;

/**
 * @internal
 */
final class RenderState implements ReplicableContext
{
    public const string CONTEXT_KEY = '__view.render';

    public int $renderCount = 0;

    /** @var array<array-key, true> */
    public array $renderedOnce = [];

    /** @var list<array{iteration: int, index: int, remaining: ?int, count: ?int, first: bool, last: ?bool, odd: bool, even: bool, depth: int, parent: ?stdClass}> */
    public array $loops = [];

    /** @var array<string, string> */
    public array $sections = [];

    /** @var list<string> */
    public array $sectionStack = [];

    /** @var array<string, array<int, string>> */
    public array $pushes = [];

    /** @var array<string, array<int, string>> */
    public array $prepends = [];

    /** @var list<string> */
    public array $pushStack = [];

    /** @var array<string, string> */
    public array $fragments = [];

    /** @var list<string> */
    public array $fragmentStack = [];

    /** @var list<Closure|Htmlable|RawTemplate|string|ViewContract> */
    public array $componentStack = [];

    /** @var array<int, array<string, mixed>> */
    public array $componentData = [];

    /** @var array<string, mixed> */
    public array $currentComponentData = [];

    /** @var array<int, array<string, null|ComponentSlot|string>> */
    public array $slots = [];

    /** @var array<int, list<array{string, array<string, mixed>}>> */
    public array $slotStack = [];

    /** @var list<array<array-key, mixed>> */
    public array $translationReplacements = [];

    /**
     * Get the current render state, creating it on the first write.
     */
    public static function current(): self
    {
        return self::existing() ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get the current render state without starting a render.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Give a child coroutine its own stacks while preserving the objects supplied as view data.
     */
    public function replicate(): static
    {
        return clone $this;
    }
}
