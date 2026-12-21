<?php

declare(strict_types=1);

namespace Hypervel\Engine\Exceptions;

enum Http2StreamFailure
{
    case Draining;
    case StreamLimitReached;
    case StreamClosed;
    case Disconnected;
}
