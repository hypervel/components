<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Closure;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\View\View;
use Hypervel\Support\Arr;
use Hypervel\View\Component;
use Hypervel\View\ComponentSlot;
use Hypervel\View\RawTemplate;
use Hypervel\View\RenderState;
use InvalidArgumentException;
use LogicException;

use function array_key_exists;
use function array_merge;
use function array_pop;
use function count;
use function func_num_args;
use function ob_get_clean;
use function ob_start;
use function trim;

trait ManagesComponents
{
    /**
     * Start a component rendering process.
     *
     * @param array<string, mixed> $data
     */
    public function startComponent(View|Htmlable|RawTemplate|Closure|string $view, array $data = []): void
    {
        if (ob_start()) {
            $state = RenderState::current();
            $state->componentStack[] = $view;
            $current = $this->currentComponent();
            $state->componentData[$current] = $data;
            $state->slots[$current] = [];
        }
    }

    /**
     * Get the first view that actually exists from the given list, and start a component.
     *
     * @param array<int, string> $names
     * @param array<string, mixed> $data
     */
    public function startComponentFirst(array $names, array $data = []): void
    {
        $name = Arr::first($names, function ($item) {
            return $this->exists($item);
        }) ?? throw new InvalidArgumentException('None of the views in the given array exist.');

        $this->startComponent($name, $data);
    }

    /**
     * Render the current component.
     */
    public function renderComponent(): string
    {
        $state = RenderState::current();
        $view = array_pop($state->componentStack) ?? throw new LogicException('Cannot end a component that was not started.');
        $previousComponentData = $state->currentComponentData;
        $data = $this->componentData();
        $state->currentComponentData = $previousComponentData === [] ? $data : array_merge($previousComponentData, $data);

        try {
            return $this->renderComponentView($view, $data);
        } finally {
            // A nested render can restore its parent or finish the outermost render.
            $state = RenderState::existing();
            if ($state !== null || $previousComponentData !== []) {
                $state ??= RenderState::current();
                $state->currentComponentData = $previousComponentData;
            }
        }
    }

    /** @internal */
    public function renderComponentInstance(Component $component): string
    {
        if (! $component->shouldRender()) {
            return '';
        }

        $view = $component->render();

        return $this->renderComponentView($view, $component->data());
    }

    /** @param array<string, mixed> $data */
    private function renderComponentView(View|Htmlable|RawTemplate|Closure|string $view, array $data): string
    {
        $view = value($view, $data);

        if ($view instanceof View) {
            return $view->with($data)->render();
        }
        if ($view instanceof Htmlable) {
            return $view->toHtml();
        }
        return $view instanceof RawTemplate
            ? $this->inlineView($view->template, $data)->render()
            : $this->make($view, $data)->render();
    }

    /**
     * Get the data for the given component.
     *
     * @return array<string, mixed>
     */
    protected function componentData(): array
    {
        // @phpstan-ignore argument.type (the buffer opened when the component started is still active)
        $defaultSlot = new ComponentSlot(trim(ob_get_clean()));
        $state = RenderState::current();
        $index = count($state->componentStack);
        $currentSlots = $state->slots[$index] ?? [];
        $slots = ['__default' => $defaultSlot];

        if ($currentSlots !== []) {
            $slots = array_merge($slots, $currentSlots);
        }

        return array_merge(
            $state->componentData[$index] ?? [],
            ['slot' => $defaultSlot],
            $currentSlots,
            ['__hypervel_slots' => $slots]
        );
    }

    /**
     * Get an item from the component data that exists above the current component.
     */
    public function getConsumableComponentData(string $key, mixed $default = null): mixed
    {
        $state = RenderState::existing();

        if ($state === null) {
            return value($default);
        }

        if (array_key_exists($key, $state->currentComponentData)) {
            return $state->currentComponentData[$key];
        }

        for ($index = count($state->componentStack) - 1; $index >= 0; --$index) {
            $data = $state->componentData[$index] ?? [];

            if (array_key_exists($key, $data)) {
                return $data[$key];
            }
        }

        return value($default);
    }

    /**
     * Start the slot rendering process.
     *
     * @param array<string, mixed> $attributes
     */
    public function slot(string $name, ?string $content = null, array $attributes = []): void
    {
        $state = RenderState::current();
        $current = $this->currentComponent();

        if (func_num_args() === 2 || $content !== null) {
            $state->slots[$current][$name] = $content;
        } elseif (ob_start()) {
            $state->slots[$current][$name] = '';
            $state->slotStack[$current][] = [$name, $attributes];
        }
    }

    /**
     * Save the slot content for rendering.
     */
    public function endSlot(): void
    {
        $state = RenderState::current();
        $current = $this->currentComponent();
        // @phpstan-ignore offsetAccess.nonArray (a slot was started)
        [$name, $attributes] = array_pop($state->slotStack[$current]);

        // @phpstan-ignore argument.type (the buffer opened when the slot started is still active)
        $state->slots[$current][$name] = new ComponentSlot(trim(ob_get_clean()), $attributes);
    }

    /**
     * Get the index for the current component.
     */
    protected function currentComponent(): int
    {
        return count(RenderState::existing()->componentStack ?? []) - 1;
    }

    /**
     * Flush all of the component state.
     */
    protected function flushComponents(): void
    {
        if ($state = RenderState::existing()) {
            $state->componentStack = [];
            $state->componentData = [];
            $state->currentComponentData = [];
            $state->slots = [];
            $state->slotStack = [];
        }
    }
}
