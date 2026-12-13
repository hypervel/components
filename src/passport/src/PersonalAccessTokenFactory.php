<?php

declare(strict_types=1);

namespace Hypervel\Passport;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;

use function implode;
use function json_decode;

class PersonalAccessTokenFactory
{
    /**
     * Create a new personal access token factory instance.
     */
    public function __construct(
        protected ServerFactory $servers,
    ) {
    }

    /**
     * Create a new personal access token.
     *
     * @param array<array-key, string> $scopes
     * @return PersonalAccessTokenResult<mixed>
     */
    public function make(string|int $userId, string $name, array $scopes, string $provider): PersonalAccessTokenResult
    {
        return new PersonalAccessTokenResult(
            $this->dispatchRequestToAuthorizationServer(
                $this->createRequest($userId, $name, $scopes, $provider)
            )
        );
    }

    /**
     * Create a request instance for the given client.
     *
     * @param array<array-key, string> $scopes
     */
    protected function createRequest(string|int $userId, string $name, array $scopes, string $provider): ServerRequestInterface
    {
        return (new PsrHttpFactory)->createRequest(Request::create(config()->string('app.url'), 'POST', [
            'grant_type' => 'personal_access',
            'provider' => $provider,
            'user_id' => (string) $userId,
            'scope' => implode(' ', $scopes),
            'name' => $name,
        ]));
    }

    /**
     * Dispatch the given request to the authorization server.
     *
     * @return array<string, mixed>
     */
    protected function dispatchRequestToAuthorizationServer(ServerRequestInterface $request): array
    {
        return json_decode($this->servers->personalAccessServer()->respondToAccessTokenRequest(
            $request,
            app(ResponseInterface::class)
        )->getBody()->__toString(), true);
    }
}
