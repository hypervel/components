<?php

declare(strict_types=1);

namespace Hypervel\Console\View;

enum TaskResult
{
    case Success;
    case Failure;
    case Skipped;
}
