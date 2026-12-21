<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures;

use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Engines\Engine;

abstract class FilterDeleteEngine extends Engine implements DeletesByFilter
{
}
