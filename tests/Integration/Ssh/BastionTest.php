<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ssh;

use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Tests\Integration\Ssh\Concerns\InteractsWithSshServer;
use Hypervel\Tests\Ssh\TestCase;

class BastionTest extends TestCase
{
    use InteractsWithRedis;
    use InteractsWithSshServer;

    /**
     * Assert commands can run through one SSH bastion.
     */
    public function testItRunsACommandThroughOneBastion(): void
    {
        $result = $this->sshOneHopConnection()->run('printf one-hop');

        $this->assertTrue($result->successful());
        $this->assertSame('one-hop', $result->output());
    }

    /**
     * Assert commands can run through two SSH bastions.
     */
    public function testItRunsACommandThroughTwoBastions(): void
    {
        $result = $this->sshTwoHopConnection()->run('printf two-hop');

        $this->assertTrue($result->successful());
        $this->assertSame('two-hop', $result->output());
    }
}
