<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

enum FoldMode
{
    case Flow;
    case Block;
    case Quoted;
}
