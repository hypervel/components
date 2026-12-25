<?php

declare(strict_types=1);

use function Hypervel\Prompts\select;
use function PHPStan\Testing\assertType;

/** @var array<int, string> $labelsById */
assertType('string', select('Type', ['empty' => 'Empty', 'resource' => 'Resource']));
assertType('string', select('Type', ['Empty', 'Resource']));
assertType('string', select('Type', ['empty' => 'Empty'], default: 'empty'));
assertType('int|string', select('Type', $labelsById));
assertType('int|string', select('Type', ['empty' => 'Empty'], default: 1));
assertType('int|string', select('Type', ['empty' => 'Empty'], transform: fn (string $value) => $value));
