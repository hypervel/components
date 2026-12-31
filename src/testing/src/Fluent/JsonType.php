<?php

declare(strict_types=1);

namespace Hypervel\Testing\Fluent;

enum JsonType: string
{
    case String = 'string';
    case Int = 'int';
    case Float = 'float';
    case Bool = 'bool';
    case Null = 'null';
}
