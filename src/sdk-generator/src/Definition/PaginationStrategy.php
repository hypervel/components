<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum PaginationStrategy
{
    case Page;
    case Offset;
    case Cursor;
    case Links;
    case LinkHeader;
}
