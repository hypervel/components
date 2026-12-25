<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Testing;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;

/**
 * PHPStan's extension installer adds every installed extension to every
 * configuration, so a test configuration cannot leave the source rules out.
 */
class KeepOnlyDoubleModeErrors implements IgnoreErrorExtension
{
    /**
     * Determine whether the error comes from another rule.
     */
    public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
    {
        return $error->getIdentifier() !== RequireExplicitDoubleModeRule::IDENTIFIER;
    }
}
