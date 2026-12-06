<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

readonly class TypeConfiguration
{
    /**
     * Hold type and representation policies independently of their builders.
     *
     * @param list<TypeRule> $rules
     * @param list<EnumRule> $enums
     * @param list<array{schema: string, property: string, mapping: array<string, string>, source: ?string}> $discriminators
     */
    public function __construct(
        public string $definition,
        public array $rules,
        public array $enums,
        public array $discriminators,
        public string $dateFormat,
        public string $dateTimeFormat,
        public ?EnumMode $defaultEnumMode = null,
    ) {
    }
}
