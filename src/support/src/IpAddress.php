<?php

declare(strict_types=1);

namespace Hypervel\Support;

use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

use function chr;
use function filter_var;
use function inet_ntop;
use function inet_pton;
use function intdiv;
use function str_contains;
use function str_pad;
use function str_repeat;
use function str_starts_with;
use function substr;

class IpAddress
{
    protected const int DEFAULT_IPV6_PREFIX_LENGTH = 64;

    /**
     * The prefix length that IPv6 addresses are reduced to.
     */
    protected static int $ipv6PrefixLength = self::DEFAULT_IPV6_PREFIX_LENGTH;

    /**
     * Get the network that requests from the given IP address should be attributed to.
     */
    public static function network(string $address, ?int $ipv6PrefixLength = null): string
    {
        if ($ipv6PrefixLength !== null) {
            static::validateIpv6PrefixLength($ipv6PrefixLength);
        }

        if (! str_contains($address, ':')) {
            return $address;
        }

        $packed = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? @inet_pton($address) : false;

        if ($packed === false) {
            return $address;
        }

        if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        $length = $ipv6PrefixLength ?? static::$ipv6PrefixLength;

        if ($length === 128) {
            return (string) inet_ntop($packed);
        }

        $mask = str_repeat("\xff", intdiv($length, 8));

        if ($length % 8 > 0) {
            $mask .= chr(0xFF << (8 - $length % 8) & 0xFF);
        }

        return inet_ntop($packed & str_pad($mask, 16, "\0")) . '/' . $length;
    }

    /**
     * Set the prefix length that IPv6 addresses are reduced to.
     *
     * The prefix length persists in static state for the worker lifetime and
     * applies to every subsequent call to network().
     */
    #[BootOnly]
    public static function useIpv6PrefixLength(int $length): void
    {
        static::validateIpv6PrefixLength($length);

        static::$ipv6PrefixLength = $length;
    }

    /**
     * Validate that an IPv6 prefix length is within the valid CIDR range.
     *
     * @throws InvalidArgumentException
     */
    protected static function validateIpv6PrefixLength(int $length): void
    {
        if ($length < 0 || $length > 128) {
            throw new InvalidArgumentException("IPv6 prefix length must be between 0 and 128, {$length} given.");
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$ipv6PrefixLength = self::DEFAULT_IPV6_PREFIX_LENGTH;
    }
}
