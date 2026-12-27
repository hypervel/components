<?php

declare(strict_types=1);

namespace Hypervel\Sentinel\Drivers;

use Hypervel\Http\Request;
use Hypervel\Support\Str;
use RuntimeException;

use function sprintf;

class Hypervel extends Driver
{
    /**
     * Authorize access for the request.
     *
     * @throws RuntimeException
     */
    public function authorize(Request $request): bool
    {
        if (! $this->app()->environment('local')) {
            return true;
        }

        // @phpstan-ignore argument.type (a served request has a client address)
        if ($this->isPrivateIp($request->ip())
            && ! $request->isFromTrustedProxy()
            && Str::endsWith($request->host(), ['.sharedwithexpose.com', '.ngrok-free.app', '.ngrok.io'])) {
            throw new RuntimeException(
                sprintf('Unable to access "%s /%s" using "local" environment, please change the environment or configure trusted proxies: https://hypervel.org/docs/requests#configuring-trusted-proxies', $request->method(), $request->path())
            );
        }

        // A tunnel can forward public traffic over loopback, even inside a container.
        return $this->authorizeAccessingViaReverseProxies($request);
    }
}
