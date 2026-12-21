<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes\Validation;

use Attribute;
use Hypervel\Data\Support\Validation\References\FieldReference;
use Hypervel\Support\Arr;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Prohibits extends StringValidationAttribute
{
    /** @var list<FieldReference> */
    protected array $fields = [];

    /**
     * Create a prohibits rule attribute.
     *
     * @param array<array-key, FieldReference|string>|FieldReference|string ...$fields
     */
    public function __construct(array|string|FieldReference ...$fields)
    {
        foreach (Arr::flatten($fields) as $field) {
            $this->fields[] = $this->parseFieldReference($field);
        }
    }

    /**
     * Get the Validator rule keyword.
     */
    public static function keyword(): string
    {
        return 'prohibits';
    }

    /**
     * Get the rule parameters.
     */
    public function parameters(): array
    {
        return [
            $this->fields,
        ];
    }
}
