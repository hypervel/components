<?php

declare(strict_types=1);

namespace Modules\Blog\Support;

class InternalHelper
{
    public static function secret(): string
    {
        return 'internal';
    }
}
