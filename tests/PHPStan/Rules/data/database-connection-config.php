<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\DatabaseConnectionConfig;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Facades\Config;

use function sprintf;

function check(Repository $config, string $name, string $field, bool $reporting): void
{
    $config->array("database.connections.{$name}");
    Config::set('database.connections.' . $name . '.database', 'test');
    config(sprintf('database.connections.%s.driver', $name));
    config(["database.connections.{$name}.read" => []]);

    $fixed = $reporting ? 'reporting' : 'default';
    $config->array("database.connections.{$fixed}");
    $config->get("database.connections.mysql.{$field}");
    $config->array('database.connections')[$name];
    echo "database.connections.{$name}";
}
