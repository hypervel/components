<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Feature;

use Hypervel\Saloon\Http\Faking\FakeResponse;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Tests\Saloon\Fixtures\Connectors\TestConnector;
use Hypervel\Tests\Saloon\Fixtures\Requests\UserRequest;
use Hypervel\Tests\Saloon\TestCase;

class SimulatedResponsePayloadTest extends TestCase
{
    public function testIfASimulatedResponsePayloadWasProvidedBeforeMockResponseItWillTakePriority(): void
    {
        $mockClient = new MockClient([
            new MockResponse(['name' => 'Sam'], 200, ['X-Greeting' => 'Howdy']),
        ]);

        $fakeResponse = new FakeResponse(['name' => 'Gareth'], 201, ['X-Greeting' => 'Hello']);

        $request = new UserRequest;
        $request->middleware()->onRequest(fn (): FakeResponse => $fakeResponse);

        $response = TestConnector::make()->send($request, $mockClient);

        $this->assertSame(['name' => 'Gareth'], $response->json());
        $this->assertSame(201, $response->status());
        $this->assertSame('Hello', $response->header('X-Greeting'));
    }
}
