<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Support;

use ArrayAccess;
use IteratorAggregate;

/**
 * @extends Arrayable<array<array-key, mixed>>
 * @extends ArrayAccess<array-key, mixed>
 * @extends IteratorAggregate<array-key, mixed>
 */
interface ValidatedData extends Arrayable, ArrayAccess, IteratorAggregate
{
}
