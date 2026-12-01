<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Json;

use Hypervel\Yaml\Schema\Tags\NullTag as BaseNullTag;

class NullTag extends BaseNullTag
{
    protected const string PATTERN = '/\Anull\z/';
}
