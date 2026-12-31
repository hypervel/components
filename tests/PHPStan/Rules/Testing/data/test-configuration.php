<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Testbench\TestCase;
use Hypervel\Testing\TestResponse;

use function Hypervel\Testbench\artisan;

class ConsoleTest extends TestCase
{
    public function inspect(): void
    {
        sleep(1);
        $this->artisan('env');
        (void) $this->artisan('env');
        artisan($this, 'env');
        $this->get('/missing')->assertNotFound(404);
        new class extends TestResponse {};
        new TestResponse(request: null);
        $response = $this->get('/profile');
        echo $response['name'];
        (void) isset($response['name']);
        (void) isset($response->json()['name']);
        $response->offsetGet('name');
    }
}

interface BasicReader
{
    public function read(): string;
}

interface SizedReader
{
    public function read(int $bytes): string;
}

function readChunk(BasicReader&SizedReader $reader): string
{
    return $reader->read(1024);
}
