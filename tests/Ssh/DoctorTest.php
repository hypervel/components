<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Ssh\Doctor;
use Hypervel\Ssh\Exceptions\SshExtensionMissingException;
use Hypervel\Tests\TestCase;

use function function_exists;

class DoctorTest extends TestCase
{
    /**
     * Assert the doctor returns a structured capability report.
     */
    public function testReportContainsSshCapabilityInformation(): void
    {
        $report = (new Doctor)->report();

        $this->assertArrayHasKey('swoole_version', $report);
        $this->assertArrayHasKey('ssh2_functions_available', $report);
        $this->assertArrayHasKey('ssh2_provider', $report);
        $this->assertArrayHasKey('swoole_ssh2', $report);
        $this->assertArrayHasKey('ssh2_api_ready', $report);
        $this->assertArrayHasKey('sftp_stream_wrapper', $report);
        $this->assertArrayHasKey('sha256_fingerprints', $report);
        $this->assertArrayHasKey('raw_hostkey', $report);
        $this->assertSame(function_exists('ssh2_send_signal'), $report['command_signals']);
        $this->assertArrayHasKey('rsync_binary', $report);
        $this->assertArrayHasKey('ssh_binary', $report);
        $this->assertArrayHasKey('ssh_agent_socket', $report);
        $this->assertArrayHasKey('agent_auth_available', $report);
    }

    /**
     * Assert the installed stock Swoole runtime satisfies every readiness check.
     */
    public function testInstalledSwooleRuntimeIsReady(): void
    {
        $doctor = new Doctor;

        $doctor->assertReady();

        $this->assertSame('swoole', $doctor->ssh2Provider());
        $this->assertTrue($doctor->hasRequiredSsh2Api());
    }

    /**
     * Assert readiness depends on Swoole owning ssh2_connect.
     */
    public function testAssertReadyRequiresSwooleProvidedSsh2Functions(): void
    {
        $doctor = new class extends Doctor {
            public function hasSwooleSsh2(): bool
            {
                return false;
            }
        };

        $this->expectException(SshExtensionMissingException::class);
        $this->expectExceptionMessage('--with-swoole-ssh2');

        $doctor->assertReady();
    }

    /**
     * Assert readiness requires the complete permanent Swoole SSH2 API.
     */
    public function testAssertReadyRequiresCompletePermanentSsh2Api(): void
    {
        $doctor = new class extends Doctor {
            public function hasSwooleSsh2(): bool
            {
                return true;
            }

            public function hasRequiredSsh2Api(): bool
            {
                return false;
            }
        };

        $this->expectException(SshExtensionMissingException::class);
        $this->expectExceptionMessage('complete Swoole SSH2 function, constant, and stream-wrapper API');

        $doctor->assertReady();
    }

    /**
     * Assert successful readiness checks are cached for the worker lifetime.
     */
    public function testAssertReadyCachesSuccessfulChecks(): void
    {
        $doctor = new class extends Doctor {
            public int $providerChecks = 0;

            public int $apiChecks = 0;

            public function hasSwooleSsh2(): bool
            {
                ++$this->providerChecks;

                return true;
            }

            public function hasRequiredSsh2Api(): bool
            {
                ++$this->apiChecks;

                return true;
            }
        };

        $doctor->assertReady();
        $doctor->assertReady();

        $this->assertSame(1, $doctor->providerChecks);
        $this->assertSame(1, $doctor->apiChecks);
    }
}
