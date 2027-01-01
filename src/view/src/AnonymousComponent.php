<?php

declare(strict_types=1);

namespace Hypervel\View;

use Hypervel\Contracts\View\View;

class AnonymousComponent extends Component
{
    /** @param View|view-string $view */
    public function __construct(protected readonly View|string $view)
    {
    }

    /**
     * Get the view / view contents that represent the component.
     */
    public function render(): View|string
    {
        return $this->view;
    }

    /** @return array{attributes: ComponentAttributeBag} */
    public function data(): array
    {
        return ['attributes' => $this->attributes ??= $this->newAttributeBag()];
    }
}
