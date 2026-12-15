<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Tests\TestCase;

use function serialize;

class JobContextTest extends TestCase
{
    public function testReadsDecodedScalarsFromVisibleAndHiddenContext(): void
    {
        $payload = [
            JobContext::PAYLOAD_KEY => [
                'data' => [
                    'string' => serialize('tenant-1'),
                    'int' => serialize(42),
                    'float' => serialize(3.5),
                    'bool' => serialize(true),
                    'array' => serialize(['nested']),
                    'object' => serialize(new JobContextDisallowedPayloadObject),
                    'raw' => 123,
                ],
                'hidden' => [
                    'owner' => serialize('lock-owner'),
                    'null' => serialize(null),
                ],
            ],
        ];

        $this->assertSame('tenant-1', JobContext::value($payload, 'string'));
        $this->assertSame(42, JobContext::value($payload, 'int'));
        $this->assertSame(3.5, JobContext::value($payload, 'float'));
        $this->assertTrue(JobContext::value($payload, 'bool'));
        $this->assertNull(JobContext::value($payload, 'array'));
        $this->assertNull(JobContext::value($payload, 'object'));
        $this->assertNull(JobContext::value($payload, 'raw'));
        $this->assertNull(JobContext::value($payload, 'missing'));

        $this->assertSame('lock-owner', JobContext::hidden($payload, 'owner'));
        $this->assertNull(JobContext::hidden($payload, 'null'));
        $this->assertNull(JobContext::hidden($payload, 'missing'));
        $this->assertNull(JobContext::value([], 'string'));
        $this->assertFalse(JobContextDisallowedPayloadObject::$wokeUp);
    }
}

class JobContextDisallowedPayloadObject
{
    public static bool $wokeUp = false;

    public function __wakeup(): void
    {
        static::$wokeUp = true;
    }
}
