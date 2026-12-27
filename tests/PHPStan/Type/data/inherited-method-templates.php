<?php

declare(strict_types=1);

namespace InheritedMethodTemplates;

use Hypervel\Sentry\Hub;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;

use function PHPStan\Testing\assertType;

/**
 * @param Collection<int, string> $eager
 * @param LazyCollection<int, string> $lazy
 */
function inheritedTemplates(Collection $eager, LazyCollection $lazy, Hub $hub, mixed $unknown, string $name): void
{
    // PHPStan needs the parent method templates repeated here when arguments cannot infer them.
    assertType('Hypervel\Support\Collection<(int|string), string>', $eager->keyBy(fn (string $value) => $unknown));
    assertType('Hypervel\Support\LazyCollection<(int|string), string>', $lazy->keyBy(fn (string $value) => $unknown));
    assertType('Hypervel\Support\LazyCollection<(int|string), array<int, mixed>>', $lazy->mapToDictionary(fn (string $value) => $unknown));
    assertType('Hypervel\Support\LazyCollection<int, array<mixed>>', $lazy->crossJoin($unknown));
    assertType('Hypervel\Support\LazyCollection<int, mixed>', $lazy->merge($unknown));
    assertType('Hypervel\Support\LazyCollection<int, mixed>', $lazy->mergeRecursive($unknown));
    assertType('Sentry\Integration\IntegrationInterface|null', $hub->getIntegration($name));
    assertType('mixed', $hub->withScope($unknown));
}
