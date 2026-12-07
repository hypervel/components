<?php

declare(strict_types=1);

use Hypervel\Config\Repository as ConcreteRepository;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Facades\Config;

use function PHPStan\Testing\assertType;

function assertConfigContractTypes(Repository $config, ConcreteRepository $concreteConfig, string $key): void
{
    // Conditional return on get() narrows multi-key reads to array while keeping single-key reads mixed.
    assertType('array<mixed>', $config->get(['app.name', 'app.env' => 'production']));
    assertType('mixed', $config->get($key));
    assertType('array<mixed>', Config::get(['app.name', 'app.env' => 'production']));
    assertType('mixed', Config::get($key));

    // set() accepts mixed integer- and string-keyed arrays matching Repository::set().
    $config->set(['key1' => 'value1', 'key2']);
    Config::set(['key1' => 'value1', 'key2']);

    // Concrete getMany() and Config::getMany() return typed arrays and accept mixed key lists/defaults.
    assertType('array<mixed>', $concreteConfig->getMany(['app.name', 'app.env' => 'production']));
    assertType('array<mixed>', Config::getMany(['app.name', 'app.env' => 'production']));
}
