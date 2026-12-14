<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

$loader = new ClassLoader;
$loader->addPsr4('DisabledModuleFixture\Caller\\', dirname(__DIR__) . '/modules/caller/src');
$loader->register();
