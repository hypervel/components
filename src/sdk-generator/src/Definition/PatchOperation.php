<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum PatchOperation: string
{
    case Add = 'add';
    case Replace = 'replace';
    case Remove = 'remove';
    case Move = 'move';
}
