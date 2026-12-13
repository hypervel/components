<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\View\Components;

use Hypervel\Contracts\View\View;
use Hypervel\View\Component;

class Badge extends Component
{
    /**
     * Create a new component instance.
     */
    public function __construct(
        public string $label,
    ) {
    }

    /**
     * Get the view that represents the component.
     */
    public function render(): View
    {
        return view('blog::components.badge');
    }
}
