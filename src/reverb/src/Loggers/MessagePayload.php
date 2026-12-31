<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Loggers;

use Hypervel\Support\Redactor;
use SensitiveParameter;

use function array_key_exists;
use function is_array;
use function is_string;
use function json_decode;
use function ltrim;

final class MessagePayload
{
    /** @return array<array-key, mixed> */
    public static function decode(#[SensitiveParameter] string $message): array
    {
        $frame = json_decode($message, true);
        if (! is_array($frame)) {
            return ['message' => Redactor::OMITTED];
        }

        // Pusher can encode each of these fields as a separate JSON document.
        if (is_string($frame['data'] ?? null)) {
            $frame['data'] = self::decodeField($frame['data']);
        }
        if (is_array($frame['data'] ?? null)) {
            if (array_key_exists('auth', $frame['data'])) {
                $frame['data']['auth'] = Redactor::REDACTED;
            }
            if (is_string($frame['data']['channel_data'] ?? null)) {
                $frame['data']['channel_data'] = self::decodeField($frame['data']['channel_data']);
            }
        }

        return $frame;
    }

    /** @return array<array-key, mixed>|string */
    private static function decodeField(string $value): array|string
    {
        $first = ltrim($value)[0] ?? '';
        if ($first !== '{' && $first !== '[') {
            return $value;
        }

        return json_decode($value, true) ?? Redactor::OMITTED;
    }
}
