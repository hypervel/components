<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Yaml11;

use Hypervel\Yaml\Schema\Tags\FloatTag as BaseFloatTag;

class FloatTag extends BaseFloatTag
{
    protected const array FORMATS = [
        '' => '/\A[-+]?(?:[0-9][0-9_]*\.[0-9_]*|\._*[0-9][0-9_]*)\z/',
        'EXP' => '/\A[-+]?(?:[0-9][0-9_]*\.[0-9_]*|\._*[0-9][0-9_]*)[eE][-+][0-9]+\z/',
        'TIME' => '/\A[-+]?[0-9][0-9_]*(?::[0-5]?[0-9])++\.[0-9_]*\z/',
    ];

    protected const string DECIMAL_INTEGER = '/\A[-+]?(?:0|[1-9][0-9_]*)\z/';
}
