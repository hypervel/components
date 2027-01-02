<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\View\Fixtures;

use Hypervel\View\Component;
use Hypervel\View\RawTemplate;

class Badge extends Component
{
    /**
     * Create a badge for the given item.
     */
    public function __construct(public string $label = 'Inbox')
    {
    }

    /**
     * Render the badge with both kinds of method variable.
     */
    public function render(): RawTemplate
    {
        return new RawTemplate('<span>{{ $title }}{{ $count(3) }}</span>');
    }

    /**
     * Get the badge title.
     */
    public function title(): string
    {
        return $this->label;
    }

    /**
     * Format the item count.
     */
    public function count(int $items): string
    {
        return " ({$items})";
    }

    /**
     * Get the accessible label.
     */
    public function description(): string
    {
        return $this->label . ' items';
    }

    /**
     * Determine whether to highlight the badge.
     */
    public function highlighted(int $items): bool
    {
        return $items > 0;
    }

    /**
     * Get the badge color.
     */
    public function color(): string
    {
        return 'blue';
    }
}
