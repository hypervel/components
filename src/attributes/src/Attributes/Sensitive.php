<?php

declare(strict_types=1);

namespace Hypervel\Support\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Sensitive
{
}
