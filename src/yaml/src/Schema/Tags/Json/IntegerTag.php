<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Json;

use Hypervel\Yaml\Schema\Tags\IntegerTag as BaseIntegerTag;

class IntegerTag extends BaseIntegerTag
{
    protected const array FORMATS = [
        '' => [10, 0, '/\A-?(?:0|[1-9][0-9]*)\z/'],
    ];
}
