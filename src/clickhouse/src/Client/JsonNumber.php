<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\Contracts\Container\Transient;
use InvalidArgumentException;

use function preg_match;

/**
 * @internal retain numeric tokens when native definition JSON must be re-encoded
 */
readonly class JsonNumber implements Transient
{
    /**
     * Validate the complete token before allowing verbatim JSON output.
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/', $value) !== 1) {
            throw new InvalidArgumentException('A JSON number must contain exactly one valid numeric token.');
        }
    }
}
