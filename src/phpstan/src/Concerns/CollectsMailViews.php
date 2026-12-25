<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Concerns;

use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;

use function array_push;

/** @internal */
trait CollectsMailViews
{
    use CollectsViewNames;

    /**
     * Get the views a mail view argument names.
     *
     * Upstream reads only a string. The mailer also takes an array, which names the HTML and
     * plain-text views at 0 and 1, or under the html and text keys. Its raw key holds text.
     *
     * @return null|list<string>
     */
    private function getMailViews(?Expr $view, Scope $scope): ?array
    {
        if ($view === null) {
            return null;
        }

        $type = $scope->getType($view);
        $views = $this->viewNamesFromType($type);

        foreach ($this->viewTypes($type) as $member) {
            foreach ($member->getConstantArrays() as $array) {
                $keys = $array->hasOffsetValueType(new ConstantIntegerType(0))->yes()
                    ? [new ConstantIntegerType(0), new ConstantIntegerType(1)]
                    : [new ConstantStringType('html'), new ConstantStringType('text')];

                foreach ($keys as $key) {
                    array_push($views, ...$this->viewNamesFromType($array->getOffsetValueType($key)));
                }
            }
        }

        return $views === [] ? null : $views;
    }
}
