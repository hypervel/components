<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum ResponseMode
{
    case Automatic;
    case Stream;
    case JsonLines;
    case NoContent;
}
