<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules;

use PHPStan\Analyser\Error;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleErrors\TransformedRuleError;

/**
 * @internal
 */
class CollectedRuleError
{
    /**
     * Keep the trait location that PHPStan's collected-data index does not store.
     *
     * @return array{traitLocation?: array{file: string, description: string}}
     */
    public static function traitLocation(?Scope $scope): array
    {
        $file = $scope?->getTraitReflection()?->getFileName();

        return $file === null ? [] : ['traitLocation' => ['file' => $file, 'description' => $scope->getFileDescription()]];
    }

    /**
     * Report a collected statement in its source file and analysis context.
     *
     * @param null|array{file: string, description: string} $traitLocation
     */
    public static function build(string $message, string $identifier, string $file, int $line, ?array $traitLocation = null, ?string $tip = null): IdentifierRuleError
    {
        if ($traitLocation !== null) {
            // @phpstan-ignore phpstanApi.constructor (The builder cannot carry both the consuming file for inline ignores and the trait file for editors.)
            $error = new Error(
                $message,
                $traitLocation['description'],
                $line,
                filePath: $file,
                traitFilePath: $traitLocation['file'],
                tip: $tip,
                identifier: $identifier,
            );

            // @phpstan-ignore phpstanApi.constructor (Pass the complete error through PHPStan's rule-error transformer unchanged.)
            return new TransformedRuleError($error);
        }

        $error = RuleErrorBuilder::message($message)->identifier($identifier)->file($file)->line($line);

        return ($tip === null ? $error : $error->tip($tip))->build();
    }
}
