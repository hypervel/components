<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Themes\Default;

use Hypervel\Prompts\Support\Utils;
use Hypervel\Prompts\Title;

use function str_replace;

class TitleRenderer extends Renderer
{
    /**
     * Render the title.
     */
    public function __invoke(Title $title): string
    {
        // A control character in the title would end the sequence early and run whatever follows it.
        $text = str_replace(["\t", "\n"], '', Utils::stripTerminalControls($title->title));

        return "\033]0;{$text}\007";
    }
}
