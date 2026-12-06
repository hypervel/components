<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums;

enum State: string
{
    case Ready = 'ready';
    case Pending = 'pending';
}
