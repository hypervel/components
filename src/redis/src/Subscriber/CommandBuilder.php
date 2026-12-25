<?php

declare(strict_types=1);

namespace Hypervel\Redis\Subscriber;

use SensitiveParameter;

use function count;
use function is_array;
use function is_int;
use function is_null;
use function strlen;

class CommandBuilder
{
    /**
     * Build a RESP (Redis Serialization Protocol) command string.
     *
     * @param null|array<array-key, mixed>|int|string $args
     */
    public static function build(#[SensitiveParameter] int|string|array|null $args): string
    {
        if ($args === 'ping') {
            return 'PING' . Constants::CRLF;
        }

        return self::encode($args);
    }

    /**
     * Encode a RESP value, treating every string inside an array as data.
     *
     * @param null|array<array-key, mixed>|int|string $value
     */
    private static function encode(#[SensitiveParameter] int|string|array|null $value): string
    {
        if (is_array($value)) {
            $result = '*' . count($value) . Constants::CRLF;

            foreach ($value as $argument) {
                $result .= self::encode($argument);
            }

            return $result;
        }

        return match (true) {
            is_null($value) => '$-1' . Constants::CRLF,
            is_int($value) => ':' . $value . Constants::CRLF,
            default => '$' . strlen($value) . Constants::CRLF . $value . Constants::CRLF,
        };
    }
}
