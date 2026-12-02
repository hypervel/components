<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Exceptions;

use InvalidArgumentException;
use Throwable;

class InvalidExpressionException extends InvalidArgumentException
{
    /**
     * Create an exception for an expression that failed to compile.
     *
     * @param list<string> $messages
     */
    public function __construct(protected array $messages, ?Throwable $previous = null)
    {
        parent::__construct('The JMESPath expression is invalid.', previous: $previous);
    }

    /**
     * Return the validation messages, with :attribute where the expression's name belongs.
     *
     * @return list<string>
     */
    public function messages(): array
    {
        return $this->messages;
    }
}
