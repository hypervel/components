<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\NamedConfigEntry;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Facades\Config;

use function sprintf;

function check(Repository $config, string $name, string $field, bool $reporting): void
{
    $config->array("database.connections.{$name}");
    Config::set('database.connections.' . $name . '.database', 'test');
    config(sprintf('database.connections.%s.driver', $name));
    config(["database.connections.{$name}.read" => []]);
    $config->string("auth.guards.{$name}.driver");
    $config->array('auth.providers.' . $name);
    config(sprintf('auth.passwords.%s.expire', $name));
    Config::set(["cache.stores.{$name}" => []]);
    $config->string("database.redis.{$name}.host");

    $fixed = $reporting ? 'reporting' : 'default';
    $config->array("database.connections.{$fixed}");
    $config->get("database.connections.mysql.{$field}");
    $config->get("database.redis.options.{$field}");
    $config->get("auth.providers.users.{$field}");
    $config->get("services.{$name}");
    $config->array('database.connections')[$name];
    echo "database.connections.{$name}";
}
