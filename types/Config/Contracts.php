<?php

declare(strict_types=1);

use Hypervel\Config\Repository as ConcreteRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Facades\Config;

use function PHPStan\Testing\assertType;

function assertConfigContractTypes(Repository $config, ConcreteRepository $concreteConfig, string $key): void
{
    assertType('mixed', $config->get($key));
    assertType('mixed', $concreteConfig->get($key));
    assertType('mixed', Config::get($key));

    // set() accepts mixed integer- and string-keyed arrays matching Repository::set().
    $config->set(['key1' => 'value1', 'key2']);
    Config::set(['key1' => 'value1', 'key2']);
}
