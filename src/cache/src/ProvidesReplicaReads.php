<?php

declare(strict_types=1);

namespace Hypervel\Cache;

/** @internal */
interface ProvidesReplicaReads
{
    public function replicaStore(): ReplicaStore;
}
