<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Http\Fixtures;

use Stringable;
use Swoole\Http\Cookie;
use Swoole\Http\Response;

use function is_string;
use function strtolower;

/**
 * A Swoole response that sends nothing and keeps the last status and body it was given.
 *
 * Headers are kept only while $headers is an array, so timed requests do not pay for them.
 */
class NullResponse extends Response
{
    public int $status = 0;

    public string $content = '';

    /**
     * @var null|array<string, array<int, string>|string|Stringable>
     */
    public ?array $headers = null;

    /**
     * @var array<string, string>
     */
    public array $cookies = [];

    /**
     * Keep the status.
     */
    public function status(int $http_code, string $reason = ''): bool
    {
        $this->status = $http_code;

        return true;
    }

    /**
     * Keep the header under its lowercase name when headers are being kept.
     */
    public function header(string $key, array|string|Stringable $value, bool $format = true): bool
    {
        if ($this->headers !== null) {
            $this->headers[strtolower($key)] = $value;
        }

        return true;
    }

    /**
     * Keep cookies sent by the response bridge during validation.
     */
    public function cookie(
        Cookie|string $name_or_object,
        string $value = '',
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        string $samesite = '',
        string $priority = '',
        bool $partitioned = false,
    ): bool {
        if ($this->headers !== null && is_string($name_or_object)) {
            $this->cookies[$name_or_object] = $value;
        }

        return true;
    }

    /**
     * Keep the body.
     */
    public function end(?string $content = null): bool
    {
        $this->content = (string) $content;

        return true;
    }
}
