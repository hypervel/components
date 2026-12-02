<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Json;

use Hypervel\Yaml\Schema\Tags\BooleanTag as BaseBooleanTag;

class BooleanTag extends BaseBooleanTag
{
    protected const string PATTERN = '/\A(?:true|false)\z/';
}
