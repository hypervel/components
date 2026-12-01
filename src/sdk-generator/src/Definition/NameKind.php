<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum NameKind
{
    case Schema;
    case Operation;
    case Resource;
    case ClassName;
    case Method;
    case Constant;
    case Property;
    case Parameter;
    case EnumCase;
}
