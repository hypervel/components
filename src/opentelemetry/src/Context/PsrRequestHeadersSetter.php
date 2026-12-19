<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Context;

use InvalidArgumentException;
use OpenTelemetry\Context\Propagation\PropagationSetterInterface;
use Psr\Http\Message\RequestInterface;

use function explode;
use function get_debug_type;
use function implode;
use function sprintf;
use function strcasecmp;
use function trim;

class PsrRequestHeadersSetter implements PropagationSetterInterface
{
    /**
     * Set a request header on an immutable PSR-7 carrier.
     * @param mixed $carrier
     */
    public function set(&$carrier, string $key, string $value): void
    {
        if (! $carrier instanceof RequestInterface) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported HTTP request carrier type [%s].',
                get_debug_type($carrier),
            ));
        }

        if (strcasecmp($key, 'baggage') === 0 && $carrier->hasHeader($key)) {
            $value = $this->mergeBaggage($carrier->getHeaderLine($key), $value);
        }

        $carrier = $carrier->withHeader($key, $value);
    }

    /**
     * Keep other vendors' members and their metadata when injecting context.
     */
    private function mergeBaggage(string $existing, string $incoming): string
    {
        $keys = [];
        foreach (explode(',', $incoming) as $member) {
            $keys[trim(explode('=', $member, 2)[0])] = true;
        }

        $members = [];
        foreach (explode(',', $existing) as $member) {
            $member = trim($member);
            if ($member !== '' && ! isset($keys[trim(explode('=', $member, 2)[0])])) {
                $members[] = $member;
            }
        }

        $members[] = $incoming;

        return implode(',', $members);
    }
}
