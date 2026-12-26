<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use RuntimeException;

use function preg_last_error_msg;
use function preg_replace;
use function sprintf;

trait CompilesComments
{
    /**
     * Compile Blade comments into an empty string.
     */
    protected function compileComments(string $value): string
    {
        $pattern = sprintf('/%s--(.*?)--%s/s', $this->contentTags[0], $this->contentTags[1]);

        return preg_replace($pattern, '', $value) ?? throw new RuntimeException(preg_last_error_msg());
    }
}
