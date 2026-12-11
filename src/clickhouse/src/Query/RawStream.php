<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Hypervel\ClickHouse\Client\Stream;

/**
 * A single-use binary export whose output may precede a server failure.
 *
 * @extends Stream<int, string>
 */
class RawStream extends Stream
{
}
