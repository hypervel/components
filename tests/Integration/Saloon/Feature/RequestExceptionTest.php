<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Saloon\Feature;

use Hypervel\Foundation\Testing\Concerns\InteractsWithServer;
use Hypervel\Saloon\Exceptions\Request\ServerException;
use Hypervel\Saloon\Exceptions\Request\Statuses\InternalServerErrorException;
use Hypervel\Saloon\Http\Response;
use Hypervel\Tests\Saloon\Fixtures\Connectors\TestConnector;
use Hypervel\Tests\Saloon\Fixtures\Requests\ErrorRequest;
use Hypervel\Tests\Saloon\TestCase;

use function sprintf;

class RequestExceptionTest extends TestCase
{
    use InteractsWithServer;

    protected int $serverPort = 19505;

    /**
     * Set up the test server connection.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpInteractsWithServer();
    }

    // An error status alone does not make the HTTP client throw.
    public function testYouCanUseTheToExceptionMethodToGetTheDefaultRequestExceptionExceptionWithARealResponse(): void
    {
        $response = (new TestConnector($this->serverUrl()))->send(new ErrorRequest);

        $this->assertInstanceOf(Response::class, $response);

        $exception = $response->toException();

        $this->assertInstanceOf(InternalServerErrorException::class, $exception);
        $this->assertInstanceOf(ServerException::class, $exception);
        $this->assertSame(
            sprintf('HTTP request returned status code 500 (GET %s:%d)', $this->getServerHost(), $this->getServerPort()),
            $exception->getMessage(),
        );
        $this->assertNull($exception->getPrevious());

        $this->expectExceptionObject($exception);

        $response->throw();
    }

    /**
     * Get the test server URL.
     */
    protected function serverUrl(): string
    {
        return sprintf('http://%s:%d', $this->getServerHost(), $this->getServerPort());
    }
}
