<?php

declare(strict_types=1);

namespace Hypervel\Data\Attributes;

use Attribute;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Container\ExecutionScopedAttribute;
use Hypervel\Data\Contracts\BaseData;
use Hypervel\Data\Exceptions\CannotFindDataClass;
use Hypervel\Support\Reflector;
use ReflectionParameter;
use UnitEnum;

use function is_a;

#[Attribute(Attribute::TARGET_PARAMETER)]
class DataScenario implements ExecutionScopedAttribute
{
    /**
     * Create a scenario attribute for an injected data object.
     */
    public function __construct(
        public string|UnitEnum $scenario,
    ) {
    }

    /**
     * Determine whether the resolved value belongs to the current execution.
     */
    public function isExecutionScoped(): bool
    {
        return true;
    }

    /**
     * Resolve the injected data object using the active scenario.
     */
    public static function resolve(self $attribute, Container $container, ReflectionParameter $parameter): BaseData
    {
        $dataClass = Reflector::getParameterClassName($parameter);

        if ($dataClass === null || ! is_a($dataClass, BaseData::class, true)) {
            $type = $parameter->getType();

            throw CannotFindDataClass::forClass(
                $dataClass ?? ($type !== null ? (string) $type : '$' . $parameter->getName()),
            );
        }

        return $dataClass::factory()
            ->withScenario($attribute->scenario)
            ->from($container->make('request'));
    }
}
