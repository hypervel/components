<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Schema\Tags\Yaml11;

use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Schema\Tags\IntegerTag as BaseIntegerTag;

use function ltrim;
use function strcmp;
use function strlen;

class IntegerTag extends BaseIntegerTag
{
    protected const array FORMATS = [
        '' => [10, 0, '/\A[-+]?(?:0|[1-9][0-9_]*)\z/'],
        'BIN' => [2, 2, '/\A[-+]?0b_*[01][01_]*\z/'],
        'OCT' => [8, 0, '/\A[-+]?0[0-7_]+\z/'],
        'HEX' => [16, 2, '/\A[-+]?0x_*[0-9a-fA-F][0-9a-fA-F_]*\z/'],
        'TIME' => [60, 0, '/\A[-+]?[1-9][0-9_]*(?::[0-5]?[0-9])++\z/'],
    ];

    protected const bool SIGNED_RADIX = true;

    /**
     * Keep sexagesimal presentation only when at least two components are required.
     */
    public function identifies(mixed $value): bool
    {
        if (! parent::identifies($value)) {
            return false;
        }

        if ($this->numberFormat !== 'TIME') {
            return true;
        }

        if ($value instanceof BigInteger) {
            $digits = ltrim($value->toString(), '-');

            return strlen($digits) > 2 || (strlen($digits) === 2 && strcmp($digits, '60') >= 0);
        }

        return $value >= 60 || $value <= -60;
    }
}
