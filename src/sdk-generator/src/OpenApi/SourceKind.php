<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

enum SourceKind
{
    case Object;
    case Array;
    case String;
    case Integer;
    case Number;
    case Boolean;
    case Null;
}
