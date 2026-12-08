<?php

declare(strict_types=1);

namespace Hypervel\Contracts\View;

interface Engine
{
    /**
     * Get the evaluated contents of the view.
     *
     * @param array<string, mixed> $data
     */
    public function get(string $path, array $data = []): string;
}
