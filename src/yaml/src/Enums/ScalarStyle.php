<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

enum ScalarStyle: string
{
    case Plain = 'plain';
    case SingleQuoted = 'single-quoted';
    case DoubleQuoted = 'double-quoted';
    case Literal = 'literal';
    case Folded = 'folded';
}
