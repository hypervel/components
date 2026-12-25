<?php

declare(strict_types=1);

use Hypervel\Support\Collection;

use function Hypervel\Prompts\datatable;
use function Hypervel\Prompts\multisearch;
use function Hypervel\Prompts\multiselect;
use function Hypervel\Prompts\search;
use function Hypervel\Prompts\select;
use function PHPStan\Testing\assertType;

/** @var array<int, string> $labelsById */
/** @var Collection<string, string> $labelsByName */
/** @var Collection<int, string> $labels */
/** @var Collection<string, array<int, string>> $rowsByName */
assertType('string', select('Type', ['empty' => 'Empty', 'resource' => 'Resource']));
assertType('string', select('Type', ['Empty', 'Resource']));
assertType('string', select('Type', ['empty' => 'Empty'], default: 'empty'));
assertType('string', select('Type', $labelsByName));
assertType('int|string', select('Type', $labelsById));
assertType('int|string', select('Type', $labels));
assertType('int|string', select('Type', ['empty' => 'Empty'], default: 1));
assertType('int|string', select('Type', ['empty' => 'Empty'], transform: fn (string $value) => $value));

assertType('string', search('Type', fn (string $value) => ['empty' => 'Empty']));
assertType('string', search('Type', fn (string $value) => ['Empty', 'Resource']));
assertType('int|string', search('Type', fn (string $value) => $labelsById));
assertType('int|string', search('Type', fn (string $value) => ['Empty'], transform: fn (string $value) => $value));

assertType('array<int, string>', multisearch('Types', fn (string $value) => ['seed' => 'Seeder']));
assertType('array<int, string>', multisearch('Types', fn (string $value) => ['Seeder', 'Factory']));
assertType('array<int|string>', multisearch('Types', fn (string $value) => $labelsById));
assertType('array<int|string>', multisearch('Types', fn (string $value) => ['Seeder'], transform: fn (array $values) => $values));

assertType('array<int, string>', multiselect('Types', $labelsByName));
assertType('array<int, string>', multiselect('Types', ['seed' => 'Seeder'], default: ['seed']));
assertType('array<int|string>', multiselect('Types', $labelsById));
assertType('array<int|string>', multiselect('Types', ['seed' => 'Seeder'], default: [1]));
assertType('mixed', datatable(['Name'], $rowsByName));
assertType('mixed', datatable([['Taylor']]));
