<?php

declare(strict_types=1);

namespace Hypervel\Doctor;

use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Support\Str;

/**
 * What Doctor knows about a diagnostic class without building it.
 *
 * Doctor selects, groups and reports diagnostics from this, and builds an instance only to run one.
 */
final readonly class DiagnosticDefinition
{
    /**
     * @param class-string<Diagnostic> $class
     */
    private function __construct(
        public string $class,
        public string $name,
        public string $group,
    ) {
    }

    /**
     * Read the definition of a diagnostic class.
     *
     * @param class-string<Diagnostic> $class
     */
    public static function for(string $class): self
    {
        $metadata = DiagnosticMetadata::of($class);
        $basename = class_basename($class);

        return new self(
            $class,
            $metadata->name ?? Str::of($basename)->snake(' ')->ucfirst()->toString(),
            $metadata->group ?? Str::kebab($basename),
        );
    }

    /**
     * Get where the diagnostic comes from.
     */
    public function source(): DiagnosticSource
    {
        return DiagnosticSource::resolve($this->class);
    }
}
