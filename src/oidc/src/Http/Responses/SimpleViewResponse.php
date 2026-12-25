<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Http\Responses;

use Closure;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Routing\ResponseFactory;
use Hypervel\Http\Request;
use Hypervel\Oidc\Contracts\LogoutViewResponse;
use Hypervel\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

use function is_string;

class SimpleViewResponse implements LogoutViewResponse, Transient
{
    /** @var array<string, mixed> */
    protected array $parameters = [];

    /**
     * Render the application's configured logout confirmation view.
     *
     * @param (Closure(array<string, mixed>): mixed)|string $view
     */
    public function __construct(protected Closure|string $view, protected ResponseFactory $responses)
    {
    }

    /**
     * Set the parameters for this response's confirmation view.
     */
    public function withParameters(array $parameters = []): static
    {
        $this->parameters = $parameters;

        return $this;
    }

    /**
     * Convert the configured view or callback into an HTTP response.
     */
    public function toResponse(Request $request): Response
    {
        return is_string($this->view)
            // @phpstan-ignore argument.type (the application chooses the view at runtime)
            ? $this->responses->view($this->view, $this->parameters)
            : Router::toResponse($request, ($this->view)($this->parameters));
    }
}
