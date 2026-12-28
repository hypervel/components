<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;

use function in_array;

/**
 * PHPStan's extension installer adds every installed extension to every
 * configuration, so a test configuration cannot leave the source rules out.
 */
class ReportOnlyIdentifiers implements IgnoreErrorExtension
{
    /** @param list<string> $identifiers */
    public function __construct(private readonly array $identifiers)
    {
    }

    public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
    {
        return ! in_array($error->getIdentifier(), $this->identifiers, true);
    }
}
