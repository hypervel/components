<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Validation;

use Hypervel\Contracts\Validation\Validator;
use Hypervel\Http\Request;

/**
 * @internal
 */
class InputFileCollisions
{
    /**
     * Fail validation for each input value that hides an uploaded file.
     */
    public static function reject(Validator $validator, Request $request): void
    {
        $keys = $request->inputFileCollisions();

        if ($keys === []) {
            return;
        }

        $validator->after(static function (Validator $validator) use ($keys): void {
            foreach ($keys as $key) {
                $validator->addFailure($key, 'uploaded');
            }
        });
    }
}
