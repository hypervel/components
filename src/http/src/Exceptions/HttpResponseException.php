<?php

declare(strict_types=1);

namespace Hypervel\Http\Exceptions;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function is_int;

class HttpResponseException extends RuntimeException
{
    /**
     * Create a new HTTP response exception instance.
     */
    public function __construct(
        protected Response $response,
        ?Throwable $previous = null
    ) {
        // PDO and query exceptions carry a string SQLSTATE code, which an exception's integer code cannot hold.
        $code = $previous?->getCode();

        parent::__construct($previous?->getMessage() ?? '', is_int($code) ? $code : 0, $previous);
    }

    /**
     * Get the underlying response instance.
     */
    public function getResponse(): Response
    {
        return $this->response;
    }
}
