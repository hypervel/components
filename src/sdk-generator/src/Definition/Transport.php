<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

enum Transport
{
    case Ordinary;
    case StreamingResponse;
    case UpgradedConnection;
}
