<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

enum ArtifactKind
{
    case Connector;
    case Resource;
    case Request;
    case Data;
    case Form;
    case Enum;
    case Authentication;
    case OAuth;
    case Pagination;
    case Support;
    case Exception;
}
