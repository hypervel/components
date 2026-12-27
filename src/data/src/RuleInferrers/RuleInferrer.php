<?php

declare(strict_types=1);

namespace Hypervel\Data\RuleInferrers;

use Hypervel\Data\Support\DataProperty;
use Hypervel\Data\Support\Validation\PropertyRules;
use Hypervel\Data\Support\Validation\ValidationContext;

interface RuleInferrer
{
    /**
     * Adjust the built-in validation rules inferred for one property.
     */
    public function handle(DataProperty $property, PropertyRules $rules, ValidationContext $context): PropertyRules;
}
