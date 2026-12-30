<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures;

use Hypervel\Scout\Contracts\DeletesByFilter;

abstract class PartitionedPurgeEngine extends PartitionedEngine implements DeletesByFilter
{
}
