<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures\Grpc;

use Generator;
use Google\Protobuf\StringValue;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Grpc\Exceptions\RpcException;
use Hypervel\Grpc\StatusCode;
use Hypervel\Tenancy\TenancyManager;

use function usleep;

class TenancyGrpcService
{
    /**
     * Create the tenancy gRPC integration fixture.
     */
    public function __construct(
        private readonly TenancyManager $tenancy,
        private readonly AuthFactory $auth,
    ) {
    }

    /**
     * Return the current tenant and selected guard.
     */
    public function unary(StringValue $request): StringValue
    {
        return $this->message(
            $request->getValue() . '|' . $this->snapshot(),
        );
    }

    /**
     * Read tenant state while lazily emitting a server stream.
     *
     * @return Generator<int, StringValue>
     */
    public function serverStream(StringValue $request): Generator
    {
        yield $this->message('stream:1|' . $this->snapshot());

        if ($request->getValue() === 'failure') {
            throw new RpcException(
                StatusCode::Unavailable,
                'The tenancy fixture stream failed.',
            );
        }

        usleep(
            $request->getValue() === 'slow'
                ? 200_000
                : 1_000,
        );

        yield $this->message('stream:2|' . $this->snapshot());
    }

    /**
     * Return only the current tenant for an unscoped route.
     */
    public function plain(StringValue $request): StringValue
    {
        return $this->message($this->tenancy->tenantKey() ?? 'none');
    }

    /**
     * Return the current tenant and selected guard.
     */
    private function snapshot(): string
    {
        return ($this->tenancy->tenantKey() ?? 'none')
            . '|'
            . $this->auth->getDefaultDriver();
    }

    /**
     * Create a string response.
     */
    private function message(string $value): StringValue
    {
        return (new StringValue)->setValue($value);
    }
}
