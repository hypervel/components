<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Mutations;

enum MutationSync: int
{
    case Async = 0;
    case CurrentReplica = 1;
    case AllReplicas = 2;
    case ActiveReplicas = 3;
}
