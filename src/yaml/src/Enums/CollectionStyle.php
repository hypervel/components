<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

enum CollectionStyle: string
{
    case Preserve = 'preserve';
    case Block = 'block';
    case Flow = 'flow';
}
