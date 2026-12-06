<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

enum SchemaDirection: string
{
    case Input = 'input';
    case Output = 'output';
}
