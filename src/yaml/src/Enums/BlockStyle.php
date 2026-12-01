<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

enum BlockStyle: string
{
    case Literal = 'literal';
    case Folded = 'folded';
}
