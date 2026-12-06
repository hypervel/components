<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;

use function preg_match;

class SourceUri
{
    /**
     * Parse a URI without silently repairing invalid source escaping.
     */
    public static function parse(string $value, string $message): Uri
    {
        if (preg_match('/%(?![0-9a-fA-F]{2})|[\x00-\x20\x7f]/', $value)) {
            throw new InvalidArgumentException($message);
        }

        return new Uri($value);
    }
}
