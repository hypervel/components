<?php

declare(strict_types=1);

namespace StaticAccessConsumer;

use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Facades;
use Hypervel\Doctor\Facades\Doctor;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Doctor\Support\Composer;
use Hypervel\DomainParser\Facades\DomainParser;
use Hypervel\JmesPath\Facades\JmesPath;
use Hypervel\JmesPath\JmesPath as JmesPathService;

Doctor::run();
DomainParser::registrableDomain('www.example.com');
JmesPath::search('a', ['a' => 1]);
EnvironmentMode::current();
EnvironmentMode::fromHypervelEnvironment('staging');
EnvironmentMode::forEnvironment('staging', ['local' => ['local']]);
Composer::command();

function names(ActiveDrivers $drivers): mixed
{
    return $drivers->redisConnections();
}

function search(JmesPathService $jmespath): mixed
{
    return $jmespath->search('a', ['a' => 1]);
}

\Hypervel\Doctor\Facades\Doctor::run();
new \Hypervel\JmesPath\Factory;
Facades\Doctor::run();
\Hypervel\Doctor\Facades\Doctor::class;
Facades\Doctor::class;
Doctor::class;
