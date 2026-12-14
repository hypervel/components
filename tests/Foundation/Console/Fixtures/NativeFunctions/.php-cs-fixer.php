<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config)->setFinder(
    Finder::create()
        ->notPath('tests/Ignored.php')
        ->in(__DIR__)
);
