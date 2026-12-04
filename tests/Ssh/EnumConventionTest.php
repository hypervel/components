<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\Algorithms\AlgorithmSecurity;
use Hypervel\Ssh\Command\StreamType;
use Hypervel\Ssh\HostKey\HostKeyPolicy;
use Hypervel\Ssh\Keys\EcdsaCurve;
use Hypervel\Ssh\Keys\KeyType;
use Hypervel\Ssh\SshDriver;
use Hypervel\Tests\TestCase;

class EnumConventionTest extends TestCase
{
    /**
     * Assert public enums use backed values for config and wire strings.
     */
    public function testBackedEnumValues(): void
    {
        $this->assertSame('swoole', SshDriver::Swoole->value);
        $this->assertSame('accept-new', HostKeyPolicy::AcceptNew->value);
        $this->assertSame('out', StreamType::Stdout->value);
        $this->assertSame('ed25519', KeyType::Ed25519->value);
        $this->assertSame('nistp256', EcdsaCurve::Nistp256->value);
        $this->assertSame('modern', AlgorithmSecurity::Modern->value);
    }
}
