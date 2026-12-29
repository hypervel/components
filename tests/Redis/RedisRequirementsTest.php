<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Redis;
use RedisException;

class RedisRequirementsTest extends TestCase
{
    use VerifiesDoubles;

    public function testServerInfoReportsTheRefusalFromTheBorrowedConnection(): void
    {
        $client = Double::for(Redis::class)->strict();
        $client->allows('getMode')->returns(Redis::ATOMIC);
        $client->expects('info')->with('server')->returns(false);
        $client->allows('getLastError')->returns("ERR unknown command 'INFO'");
        $connection = (new PhpRedisConnectionStub)->setActiveConnection($client)->shouldTransform(true);
        $redis = Double::for(RedisProxy::class)->strict();
        $redis->expects('ensureNotQueueing')->returns($redis);
        $redis->expects('withConnection')->resolves(static fn (callable $callback): array => $callback($connection));

        $this->expectException(RedisException::class);
        $this->expectExceptionMessage("ERR unknown command 'INFO'");
        RedisRequirements::serverInfo($redis);
    }

    #[DataProvider('clientVersions')]
    public function testClientRequirement(string|false $version, bool $supported): void
    {
        $error = RedisRequirements::clientError($version);

        if ($supported) {
            $this->assertNull($error);
        } else {
            $this->assertStringContainsString($version === false ? 'Install' : $version, $error);
            $this->assertStringContainsString(RedisRequirements::MINIMUM_PHPREDIS_VERSION, $error);
        }
    }

    /**
     * Provide client versions around the minimum.
     */
    public static function clientVersions(): array
    {
        return [
            'missing' => [false, false],
            'older' => ['6.3.0', false],
            'prerelease' => ['6.4.0RC3', false],
            'minimum' => ['6.4.0', true],
            'newer' => ['7.0.0', true],
        ];
    }

    #[DataProvider('serverVersions')]
    public function testServerRequirement(array $info, ?string $errorContains, bool $hashFieldExpiration = true): void
    {
        $error = RedisRequirements::serverError($info, $hashFieldExpiration);

        if ($errorContains === null) {
            $this->assertNull($error);
        } else {
            $this->assertStringContainsString($errorContains, $error);
        }
    }

    /**
     * Provide server versions, including Valkey's Redis compatibility field.
     */
    public static function serverVersions(): array
    {
        return [
            'unknown' => [[], 'Could not determine'],
            'ordinary Redis below minimum' => [['redis_version' => '7.1.0'], 'Redis >= 7.2.0', false],
            'ordinary Redis minimum' => [['redis_version' => '7.2.0'], null, false],
            'ordinary Valkey below minimum' => [['valkey_version' => '7.2.0', 'redis_version' => '7.2.4'], 'Valkey >= 8.0.0', false],
            'ordinary Valkey minimum' => [['valkey_version' => '8.0.0'], null, false],
            'old Redis' => [['redis_version' => '7.4.0'], 'Redis >= 8.0.0'],
            'minimum Redis' => [['redis_version' => '8.0.0'], null],
            'new Redis' => [['redis_version' => '9.0.0'], null],
            'old Valkey' => [['valkey_version' => '8.1.0', 'redis_version' => '8.0.0'], 'Valkey >= 9.0.0'],
            'minimum Valkey' => [['valkey_version' => '9.0.0', 'redis_version' => '7.2.0'], null],
            'new Valkey' => [['valkey_version' => '10.0.0'], null],
        ];
    }
}
