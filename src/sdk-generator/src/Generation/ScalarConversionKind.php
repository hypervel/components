<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

enum ScalarConversionKind
{
    case Native;
    case Date;
    case Enum;
    case External;
}
