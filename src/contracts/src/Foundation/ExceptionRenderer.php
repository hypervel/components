<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Foundation;

use Throwable;

interface ExceptionRenderer
{
    /**
     * Render the given exception as HTML.
     */
    public function render(Throwable $throwable): string;
}
