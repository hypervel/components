<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Hypervel\Tests\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\UnauthorizedException;
use Hypervel\Validation\ValidatesWhenResolvedTrait;
use Hypervel\Validation\ValidationException;
use Hypervel\Validation\Validator;

class ValidatesWhenResolvedTraitTest extends TestCase
{
    /**
     * Honor a boolean authorization denial without Foundation's FormRequest.
     */
    public function testRawTraitHonorsBooleanAuthorizationDenial(): void
    {
        $request = new BooleanAuthorizationRequest;

        $this->assertFalse($request->authorizationPasses());

        $this->expectException(UnauthorizedException::class);

        $request->validateResolved();
    }

    public function testFailedValidationThrowsTheExceptionInstanceSetOnTheValidator(): void
    {
        $validator = new Validator(new Translator(new ArrayLoader, 'en'), ['name' => ''], ['name' => 'required']);
        $validator->setException($exception = new ValidationException($validator));

        $this->expectExceptionObject($exception);

        try {
            (new FailingValidationRequest($validator))->validateResolved();
        } catch (ValidationException $thrown) {
            $this->assertSame($exception, $thrown);

            throw $thrown;
        }
    }
}

class FailingValidationRequest
{
    use ValidatesWhenResolvedTrait;

    public function __construct(private Validator $validator)
    {
    }

    /**
     * Get the validator for the request.
     */
    public function validator(): Validator
    {
        return $this->validator;
    }

    /**
     * Determine if the request is precognitive.
     */
    public function isPrecognitive(): bool
    {
        return false;
    }
}

class BooleanAuthorizationRequest
{
    use ValidatesWhenResolvedTrait;

    /**
     * Determine if the request is authorized.
     */
    public function authorize(): bool
    {
        return false;
    }

    /**
     * Expose the trait result for testing.
     */
    public function authorizationPasses(): bool
    {
        return $this->passesAuthorization();
    }
}
