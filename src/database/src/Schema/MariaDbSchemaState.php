<?php

declare(strict_types=1);

namespace Hypervel\Database\Schema;

use Override;

class MariaDbSchemaState extends MySqlSchemaState
{
    protected const string CLIENT = 'mariadb';

    protected const string DUMP_CLIENT = 'mariadb-dump';

    #[Override]
    protected function usesMariaDbClient(string $executable): bool
    {
        return true;
    }
}
