<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Json;

use Hypervel\Yaml\Schema\Tags\FloatTag as BaseFloatTag;

class FloatTag extends BaseFloatTag
{
    protected const array FORMATS = [
        '' => '/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]*)?(?:[eE][-+]?[0-9]+)?\z/',
    ];

    protected const string DECIMAL_INTEGER = '/\A-?(?:0|[1-9][0-9]*)\z/';

    protected const bool ALLOW_NONFINITE = false;
}
