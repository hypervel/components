<?php

declare(strict_types=1);

namespace Hypervel\Database\Connectors;

class MariaDbConnector extends MySqlConnector
{
    protected const string DRIVER = 'mariadb';
}
