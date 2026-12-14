<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema;

enum SqlSecurity: string
{
    case Definer = 'definer';
    case Invoker = 'invoker';
    case None = 'none';
}
