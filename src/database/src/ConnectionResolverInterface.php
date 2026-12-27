<?php

declare(strict_types=1);

namespace Hypervel\Database;

use UnitEnum;

interface ConnectionResolverInterface
{
    /**
     * Get a database connection instance.
     *
     * Every driver extends Connection. Eloquent and migrations rely on its methods.
     */
    public function connection(UnitEnum|string|null $name = null): Connection;

    /**
     * Get the default connection name.
     */
    public function getDefaultConnection(): ?string;

    /**
     * Set the default connection name.
     */
    public function setDefaultConnection(UnitEnum|string|null $name): void;
}
