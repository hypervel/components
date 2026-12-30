<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use function bin2hex;
use function random_bytes;
use function time;

class SearchTestPrefix
{
    public static function generate(string $base = 'test'): string
    {
        return $base . '_' . time() . '_' . bin2hex(random_bytes(8)) . '_';
    }
}
