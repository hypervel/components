<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Database\SQLiteConnection;
use Hypervel\Tests\Benchmarks\QueryBuilder\Fixtures\ReturnsAtOnce;

class InstantConnection extends SQLiteConnection
{
    use ReturnsAtOnce;
}
