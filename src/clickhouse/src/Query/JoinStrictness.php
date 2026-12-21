<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

enum JoinStrictness: string
{
    case Any = 'any';
    case All = 'all';
    case Asof = 'asof';
    case Semi = 'semi';
    case Anti = 'anti';
}
