<?php

declare(strict_types=1);

namespace Hypervel\Ai\Responses\Concerns;

use Hypervel\Http\Client\Response as HttpResponse;

use function get_mangled_object_vars;

trait HasRawResponse
{
    /**
     * The raw HTTP response, if available for the provider.
     */
    public ?HttpResponse $raw = null;

    /**
     * Set the raw HTTP response.
     */
    public function withRawResponse(?HttpResponse $response): static
    {
        $this->raw = $response;

        return $this;
    }

    /**
     * Prepare the instance for serialization, discarding the unserializable raw HTTP response.
     */
    public function __serialize(): array
    {
        $vars = get_mangled_object_vars($this);

        unset($vars['raw']);

        return $vars;
    }
}
