<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Concerns;

use Hypervel\View\ViewName;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;

use function array_push;
use function in_array;
use function str_starts_with;

/** @internal */
trait CollectsViewNames
{
    /**
     * Lowercase names of view-factory methods that accept view names.
     *
     * @var list<string>
     */
    private const array FACTORY_VIEW_METHODS = ['make', 'first', 'renderwhen', 'renderunless', 'rendereach'];

    /**
     * Determine whether the lowercased method name is a view-factory rendering method.
     */
    private function isFactoryViewMethod(string $method): bool
    {
        return in_array($method, self::FACTORY_VIEW_METHODS, true);
    }

    /**
     * Get the views named by a view-factory rendering call.
     *
     * @return null|list<string>
     */
    private function getFactoryViewNames(string $method, MethodCall|StaticCall $node, Scope $scope): ?array
    {
        return match ($method) {
            'make' => $this->getViewNames($node->getArg('view', 0)?->value, $scope),
            'first' => $this->getViewNamesWithFallbacks($node->getArg('views', 0)?->value, $scope),
            'renderwhen', 'renderunless' => $this->getViewNames($node->getArg('view', 1)?->value, $scope),
            'rendereach' => $this->getRenderEachViewNames($node, $scope),
            default => null,
        };
    }

    /**
     * Get the views a view argument names, one for each constant string its type allows.
     *
     * Upstream reads only a string literal, so a view named through a constant, or each
     * name a union allows, was not collected.
     *
     * @return null|list<string>
     */
    private function getViewNames(?Expr $view, Scope $scope): ?array
    {
        return $view === null ? null : ($this->viewNamesFromType($scope->getType($view)) ?: null);
    }

    /**
     * Inspect each alternative without expanding optional array keys into every possible combination.
     *
     * @return list<Type>
     */
    private function viewTypes(Type $type): array
    {
        return $type instanceof UnionType ? $type->getTypes() : [$type];
    }

    /**
     * Keep known view names even when another branch returns null or a different type.
     *
     * @return list<string>
     */
    private function viewNamesFromType(Type $type): array
    {
        $names = [];

        foreach ($this->viewTypes($type) as $member) {
            foreach ($member->getConstantStrings() as $name) {
                $names[] = ViewName::normalize($name->getValue());
            }
        }

        return $names;
    }

    /**
     * Get the views named by a single name or a list of fallbacks.
     *
     * @return null|list<string>
     */
    private function getViewNamesWithFallbacks(?Expr $views, Scope $scope): ?array
    {
        if ($views === null) {
            return null;
        }

        $type = $scope->getType($views);
        $names = $this->viewNamesFromType($type);

        foreach ($this->viewTypes($type) as $member) {
            $arrays = $member->getConstantArrays();

            if ($arrays === [] && $member->isIterable()->yes()) {
                array_push($names, ...$this->viewNamesFromType($member->getIterableValueType()));
            }

            foreach ($arrays as $array) {
                foreach ($array->getValueTypes() as $value) {
                    array_push($names, ...$this->viewNamesFromType($value));
                }
            }
        }

        return $names === [] ? null : $names;
    }

    /**
     * Get the item and non-raw empty views named by Factory::renderEach().
     *
     * @return null|list<string>
     */
    private function getRenderEachViewNames(MethodCall|StaticCall $node, Scope $scope): ?array
    {
        $names = $this->getViewNames($node->getArg('view', 0)?->value, $scope) ?? [];
        $empty = $node->getArg('empty', 3)?->value;

        if ($empty !== null) {
            foreach ($scope->getType($empty)->getConstantStrings() as $name) {
                if (! str_starts_with($name->getValue(), 'raw|')) {
                    $names[] = ViewName::normalize($name->getValue());
                }
            }
        }

        return $names === [] ? null : $names;
    }
}
