<?php

declare(strict_types=1);

namespace Hypervel\View;

use Hypervel\Contracts\View\View;

use function array_merge;

class AnonymousComponent extends Component
{
    /**
     * Create a new anonymous component instance.
     *
     * @param View|view-string $view
     * @param array<string, mixed> $data
     */
    public function __construct(
        protected View|string $view,
        protected array $data = []
    ) {
    }

    /**
     * Get the view / view contents that represent the component.
     */
    public function render(): View|string
    {
        return $this->view;
    }

    /**
     * Get the data that should be supplied to the view.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        return array_merge(
            ($this->data['attributes'] ?? null)?->getAttributes() ?: [],
            $this->attributes->getAttributes(),
            $this->data,
            ['attributes' => $this->attributes]
        );
    }
}
