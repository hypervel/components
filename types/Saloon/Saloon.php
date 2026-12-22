<?php

declare(strict_types=1);

use Hypervel\Saloon\Contracts\DataObjects\WithResponse;
use Hypervel\Saloon\Contracts\RequestMiddleware;
use Hypervel\Saloon\Contracts\ResponseMiddleware;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\BaseResource;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Http\SoloRequest;
use Hypervel\Saloon\Traits\Request\HasConnector;

use function PHPStan\Testing\assertType;

class SaloonTypeUserData
{
}

/** @extends Response<SaloonTypeUserData> */
class SaloonTypeUserResponse extends Response
{
}

abstract class SaloonTypeRequestWithoutDto extends Request
{
    use HasConnector;

    protected string $connector = SaloonTypeConnector::class;
}

/** @extends Request<SaloonTypeUserData> */
class SaloonTypeGetUserRequest extends Request
{
    protected Method $method = Method::GET;

    protected ?string $response = SaloonTypeUserResponse::class;

    public function resolveEndpoint(): string
    {
        return '/user';
    }

    /** @param Response<SaloonTypeUserData> $response */
    public function createDtoFromResponse(Response $response): SaloonTypeUserData
    {
        return new SaloonTypeUserData;
    }
}

/** @extends SoloRequest<SaloonTypeUserData> */
class SaloonTypeGetUserSoloRequest extends SoloRequest
{
    protected Method $method = Method::GET;

    /**
     * Resolve the standalone user endpoint.
     */
    public function resolveEndpoint(): string
    {
        return 'https://example.com/user';
    }

    /**
     * Create the user data object.
     *
     * @param Response<mixed> $response
     */
    public function createDtoFromResponse(Response $response): SaloonTypeUserData
    {
        return new SaloonTypeUserData;
    }
}

/** @extends Connector<SaloonTypeUserData> */
class SaloonTypeConnector extends Connector
{
    /**
     * Get an integration-specific value for resource type assertions.
     */
    public function integrationName(): string
    {
        return 'users';
    }

    public function resolveBaseUrl(): string
    {
        return 'https://example.com';
    }
}

/** @extends BaseResource<SaloonTypeConnector> */
class SaloonTypeUserResource extends BaseResource
{
    /**
     * Send a typed request through the resource connector.
     *
     * @return Response<SaloonTypeUserData>
     */
    public function get(): Response
    {
        assertType(SaloonTypeConnector::class, $this->connector);
        assertType('string', $this->connector->integrationName());

        return $this->connector->send(new SaloonTypeGetUserRequest);
    }
}

$resource = new SaloonTypeUserResource(new SaloonTypeConnector);
assertType('Hypervel\Saloon\Http\Response<SaloonTypeUserData>', $resource->get());
assertType(SaloonTypeUserData::class, $resource->get()->dto());

$response = (new SaloonTypeConnector)->send(new SaloonTypeGetUserRequest);

assertType('Hypervel\Saloon\Http\Response<SaloonTypeUserData>', $response);
assertType(SaloonTypeUserData::class, $response->dto());
assertType(SaloonTypeUserData::class, $response->dtoOrFail());
assertType('Hypervel\Saloon\Http\Request<SaloonTypeUserData>', $response->request());
assertType(SaloonTypeUserData::class, Response::fromResponse($response, $response->pendingRequest(), $response->toPsrRequest())->dto());

$soloRequest = new SaloonTypeGetUserSoloRequest;
assertType(SaloonTypeUserData::class, $soloRequest->send()->dto());
assertType(SaloonTypeUserData::class, (new SaloonTypeConnector)->send($soloRequest)->dto());

function assertSaloonContractTypes(
    WithResponse $dto,
    RequestMiddleware $requestMiddleware,
    ResponseMiddleware $responseMiddleware,
): void {
    $pendingRequest = (new SaloonTypeConnector)->createPendingRequest(new SaloonTypeGetUserRequest);
    $response = (new SaloonTypeConnector)->send(new SaloonTypeGetUserRequest);

    $pendingRequest->middleware()->onRequest($requestMiddleware)->onResponse($responseMiddleware);

    assertType('Hypervel\Saloon\Contracts\FakeResponse|null', $requestMiddleware($pendingRequest));
    assertType('Hypervel\Saloon\Http\Response<mixed>|null', $responseMiddleware($response));
    assertType('Hypervel\Saloon\Http\Response<mixed>', $pendingRequest->executeResponsePipeline($response));
    assertType('class-string<Hypervel\Saloon\Http\Response>|null', $pendingRequest->resolveResponseClass($response));
    assertType('Hypervel\Saloon\Http\Response<mixed>', $dto->setResponse($response)->getResponse());
}
