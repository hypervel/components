<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Yaml11;

use Hypervel\Yaml\Schema\Tags\BooleanTag as BaseBooleanTag;

class BooleanTag extends BaseBooleanTag
{
    protected const string PATTERN = '/\A(?:y|Y|yes|Yes|YES|n|N|no|No|NO|true|True|TRUE|false|False|FALSE|on|On|ON|off|Off|OFF)\z/';
}
