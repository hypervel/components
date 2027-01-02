<?php

declare(strict_types=1);

namespace Workbench\App\View\Components;

use Hypervel\View\Component;
use Hypervel\View\RawTemplate;

class Alert extends Component
{
    public function render(): RawTemplate
    {
        return new RawTemplate('<div>Alert Component</div>');
    }
}
