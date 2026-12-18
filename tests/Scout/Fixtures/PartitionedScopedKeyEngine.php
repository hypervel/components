<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures;

use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Engines\Engine;

abstract class PartitionedScopedKeyEngine extends Engine implements IssuesScopedSearchKeys, PreparesPartitionedSearch
{
}
