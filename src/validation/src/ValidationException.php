<?php

declare(strict_types=1);

namespace Hypervel\Validation;

use Exception;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

use function array_shift;
use function count;

class ValidationException extends Exception
{
    /**
     * The status code to use for the response.
     */
    public int $status = 422;

    /**
     * The path the client should be redirected to.
     */
    public ?string $redirectTo = null;

    /**
     * Create a new exception instance.
     *
     * @param ValidatorContract $validator the validator instance
     * @param null|Response $response the recommended response to send to the client
     * @param string $errorBag the name of the error bag
     */
    public function __construct(
        public ValidatorContract $validator,
        public ?Response $response = null,
        public string $errorBag = 'default'
    ) {
        parent::__construct(static::summarize($validator));
    }

    /**
     * Create a new validation exception from a plain array of messages.
     *
     * @param array<array-key, array<array-key, string>|string> $messages
     */
    public static function withMessages(array $messages): static
    {
        return new static(tap(Validator::make([], []), function ($validator) use ($messages) {
            foreach ($messages as $key => $value) {
                foreach (Arr::wrap($value) as $message) {
                    $validator->errors()->add((string) $key, $message);
                }
            }
        }));
    }

    /**
     * Create an error message summary from the validation errors.
     */
    protected static function summarize(ValidatorContract $validator): string
    {
        $messages = $validator->errors()->all();

        if (! count($messages)) {
            return $validator->getTranslator()->string('The given data was invalid.');
        }

        $message = array_shift($messages);

        if ($count = count($messages)) {
            $pluralized = $count === 1 ? 'error' : 'errors';

            $message .= ' ' . $validator->getTranslator()->choice("(and :count more {$pluralized})", $count, ['count' => $count]);
        }

        return $message;
    }

    /**
     * Get all of the validation error messages.
     *
     * @return array<array-key, array<array-key, string>>
     */
    public function errors(): array
    {
        return $this->validator->errors()->messages();
    }

    /**
     * Set the HTTP status code to be used for the response.
     *
     * @return $this
     */
    public function status(int $status): static
    {
        $this->status = $status;

        return $this;
    }

    /**
     * Set the error bag on the exception.
     *
     * @return $this
     */
    public function errorBag(string $errorBag): static
    {
        $this->errorBag = $errorBag;

        return $this;
    }

    /**
     * Set the URL to redirect to on a validation error.
     *
     * @return $this
     */
    public function redirectTo(string $url): static
    {
        $this->redirectTo = $url;

        return $this;
    }

    /**
     * Get the underlying response instance.
     */
    public function getResponse(): ?Response
    {
        return $this->response;
    }
}
