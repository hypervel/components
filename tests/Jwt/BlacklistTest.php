<?php

declare(strict_types=1);

namespace Hypervel\Tests\Jwt;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository;
use Hypervel\Jwt\Blacklist;
use Hypervel\Jwt\Contracts\StorageContract;
use Hypervel\Jwt\Exceptions\TokenInvalidException;
use Hypervel\Jwt\Storage\CacheStorage;
use Hypervel\Jwt\Validations\ExpiredClaim;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function strtotime;

class BlacklistTest extends TestCase
{
    use VerifiesDoubles;

    private StorageContract&DoubleInterface $storage;

    private Blacklist $blacklist;

    private int $testNowTimestamp;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2000-01-01T00:00:00.000000Z');

        $this->testNowTimestamp = Date::now()->timestamp;
        $this->storage = Double::for(StorageContract::class)->strict();
        $this->blacklist = new Blacklist($this->storage, refreshTTL: 20160);
    }

    public function testAddAValidTokenToTheBlacklist(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $refreshTTL = 20161;

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], ($refreshTTL + 1) * 60)
            ->returns(true);

        $this->assertTrue($this->blacklist->setRefreshTTL($refreshTTL)->add($payload));
    }

    public function testAddATokenWithNoExpToTheBlacklistForever(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], null)
            ->returns(true);

        $this->assertTrue($this->blacklist->add($payload));
    }

    public function testAddATokenWithNullExpirationToTheBlacklistForever(): void
    {
        $payload = [
            'exp' => null,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], null)
            ->returns(true);

        $this->assertTrue($this->blacklist->add($payload));
    }

    public function testAddARefreshableTokenForeverWhenTheRefreshWindowIsDisabled(): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 3600,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], null)
            ->returns(true);

        $this->assertTrue($this->blacklist->setRefreshTTL(null)->add($payload));
    }

    public function testPermanentBlacklistEntryHonorsGraceWhenRefreshWindowIsDisabled(): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 3600,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];
        $entry = ['valid_until' => $this->testNowTimestamp + 300];
        $blacklist = new Blacklist($this->storage, gracePeriod: 300, refreshTTL: null);

        $this->storage->expects('get')->with('foo')->times(2)->returns($entry, $entry);
        $this->storage->expects('add')->with('foo', $entry, null)->returns(true);

        $this->assertTrue($blacklist->add($payload));
        $this->assertFalse($blacklist->has($payload));

        CarbonImmutable::setTestNow(Date::now()->addSeconds(301));

        $this->assertTrue($blacklist->has($payload));
    }

    #[TestWith([null])]
    #[TestWith([10])]
    public function testRepeatedRevocationKeepsTheOriginalGraceDeadline(?int $refreshMinutes): void
    {
        $payload = ['exp' => $this->testNowTimestamp + 3600, 'iat' => $this->testNowTimestamp, 'jti' => 'foo'];
        $storage = new CacheStorage(new Repository(new ArrayStore));
        $blacklist = new Blacklist($storage, refreshTTL: $refreshMinutes, gracePeriod: 300);

        $this->assertTrue($blacklist->add($payload));
        CarbonImmutable::setTestNow(Date::now()->addSeconds(299));
        $this->assertTrue($blacklist->add($payload));
        $this->assertFalse($blacklist->has($payload));

        CarbonImmutable::setTestNow(Date::now()->addSecond());
        $this->assertTrue($blacklist->has($payload));
    }

    public function testAddTokenToBlacklistForeverReturnsTheStorageResult(): void
    {
        $payload = ['jti' => 'foo'];

        $this->storage->expects('forever')->with('foo', 'forever')->returns(false);

        $this->assertFalse($this->blacklist->addForever($payload));
    }

    #[DataProvider('missingIssuedAtProvider')]
    public function testMissingIssuedAtUsesTheFiniteExpirationBoundary(array $issuedAt): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 600,
            'jti' => 'foo',
            ...$issuedAt,
        ];
        $blacklist = new Blacklist($this->storage, refreshTTL: null, leeway: 60);

        $this->storage->expects('forever')->never();
        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], 12 * 60)
            ->returns(true);

        $this->assertTrue($blacklist->add($payload));
    }

    public static function missingIssuedAtProvider(): array
    {
        return [
            'absent' => [[]],
            'null' => [['iat' => null]],
        ];
    }

    public function testReturnTrueWhenAddingAnExpiredTokenToTheBlacklist(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp - 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $refreshTTL = 20161;

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], ($refreshTTL + 1) * 60)
            ->returns(true);

        $this->assertTrue($this->blacklist->setRefreshTTL($refreshTTL)->add($payload));
    }

    public function testBlacklistTtlRoundsFractionalMinutesUp(): void
    {
        CarbonImmutable::setTestNow('2000-01-01T00:00:00.500000Z');

        $nowTimestamp = Date::now()->timestamp;
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $nowTimestamp + 60,
            'nbf' => $nowTimestamp,
            'iat' => $nowTimestamp,
            'jti' => 'foo',
        ];

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $nowTimestamp], 120)
            ->returns(true);

        $this->assertTrue($this->blacklist->setRefreshTTL(0)->add($payload));
    }

    public function testLastSecondOfRetentionUsesOneMinuteWithoutAPriorRead(): void
    {
        $payload = ['exp' => $this->testNowTimestamp - 59, 'jti' => 'foo'];
        $this->storage->expects('add')->with('foo', ['valid_until' => $this->testNowTimestamp], 60)->returns(true);

        $this->assertTrue($this->blacklist->add($payload));
    }

    public function testExpirationLeewayCanDefineTheBlacklistLifetime(): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 600,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];
        $blacklist = new Blacklist($this->storage, refreshTTL: 5, leeway: 120);

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], 13 * 60)
            ->returns(true);

        $this->assertTrue($blacklist->add($payload));
    }

    #[DataProvider('refreshWindowLifetimeProvider')]
    public function testRefreshWindowCanDefineTheBlacklistLifetime(int $leeway, int $minutes): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 600,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];
        $blacklist = new Blacklist($this->storage, refreshTTL: 20, leeway: $leeway);

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], $minutes * 60)
            ->returns(true);

        $this->assertTrue($blacklist->add($payload));
    }

    /**
     * Provide leeways and the blacklist lifetime the refresh window then requires.
     *
     * @return array<string, array{int, int}>
     */
    public static function refreshWindowLifetimeProvider(): array
    {
        return [
            'no leeway' => [0, 21],
            'leeway longer than the retention margin' => [120, 23],
        ];
    }

    #[DataProvider('terminalExpirationProvider')]
    public function testTerminalTokensSkipBlacklistStorage(int $expirationOffset): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + $expirationOffset,
            'jti' => 'foo',
        ];
        $blacklist = new Blacklist($this->storage, refreshTTL: null, leeway: 60);

        $this->storage->expects('get')->never();
        $this->storage->expects('add')->never();
        $this->storage->expects('forever')->never();

        $this->assertTrue($blacklist->add($payload));
    }

    public static function terminalExpirationProvider(): array
    {
        return [
            'elapsed' => [-121],
            'exact boundary' => [-120],
        ];
    }

    public function testBlacklistEntryIsRetainedWhileExpirationLeewayStillAcceptsTheToken(): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp - 30,
            'jti' => 'foo',
        ];
        $blacklist = new Blacklist($this->storage, refreshTTL: null, leeway: 60);

        // The same jwt.leeway feeds both owners: expiration is still accepted,
        // so the entry must be written.
        (new ExpiredClaim(['leeway' => 60]))->validate($payload);

        $this->storage->expects('get')
            ->with('foo')
            ->returns(['valid_until' => $this->testNowTimestamp]);
        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], 120)
            ->returns(true);

        $this->assertTrue($blacklist->add($payload));
        $this->assertTrue($blacklist->has($payload));
    }

    public function testFiniteStorageFailureIsReturned(): void
    {
        $payload = [
            'exp' => $this->testNowTimestamp + 60,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foo',
        ];

        $this->storage->expects('add')->with('foo', Argument::type('array'), 120)->returns(false);

        $this->assertFalse($this->blacklist->setRefreshTTL(0)->add($payload));
    }

    public function testPermanentStorageFailureIsReturned(): void
    {
        $payload = ['iat' => $this->testNowTimestamp, 'jti' => 'foo'];

        $this->storage->expects('add')
            ->with('foo', ['valid_until' => $this->testNowTimestamp], null)
            ->returns(false);

        $this->assertFalse($this->blacklist->add($payload));
    }

    public function testCheckWhetherATokenHasBeenBlacklisted(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('get')->with('foobar')->returns(['valid_until' => $this->testNowTimestamp]);

        $this->assertTrue($this->blacklist->has($payload));
    }

    #[DataProvider('blacklistProvider')]
    public function testCheckWhetherATokenHasNotBeenBlacklisted(mixed $result): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('get')->with('foobar')->returns($result);

        $this->assertFalse($this->blacklist->has($payload));
    }

    public static function blacklistProvider(): array
    {
        return [
            [null],
            [0],
            [''],
            [[]],
            [['valid_until' => strtotime('+1day')]],
        ];
    }

    public function testCheckWhetherATokenHasBeenBlacklistedForever(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('get')->with('foobar')->returns('forever');

        $this->assertTrue($this->blacklist->has($payload));
    }

    public function testCheckWhetherATokenHasBeenBlacklistedWhenTheTokenIsNotBlacklisted(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('get')->with('foobar')->returns(null);

        $this->assertFalse($this->blacklist->has($payload));
    }

    public function testRemoveATokenFromTheBlacklist(): void
    {
        $payload = [
            'sub' => 1,
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('destroy')->with('foobar');

        $this->blacklist->remove($payload);
    }

    public function testSetACustomUniqueKeyForTheBlacklist(): void
    {
        $payload = [
            'sub' => '1',
            'iss' => 'http://example.com',
            'exp' => $this->testNowTimestamp + 3600,
            'nbf' => $this->testNowTimestamp,
            'iat' => $this->testNowTimestamp,
            'jti' => 'foobar',
        ];

        $this->storage->expects('get')->with('1')->returns(['valid_until' => $this->testNowTimestamp]);

        $this->assertTrue($this->blacklist->setKey('sub')->has($payload));
        $this->assertSame('1', $this->blacklist->getKey($payload));
    }

    public function testEmptyTheBlacklistPropagatesStorageFailure(): void
    {
        $this->storage->expects('flush')->throws(new RuntimeException('Flush failed.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Flush failed.');
        $this->blacklist->clear();
    }

    #[TestWith(['setGracePeriod'])]
    #[TestWith(['setRefreshTTL'])]
    public function testNegativeDurationsAreRejected(string $setter): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->blacklist->{$setter}(-1);
    }

    public function testSetAndGetTheBlacklistGracePeriod(): void
    {
        $this->assertInstanceOf(Blacklist::class, $this->blacklist->setGracePeriod(15));

        $this->assertSame(15, $this->blacklist->getGracePeriod());
    }

    public function testSetAndGetTheBlacklistRefreshTTL(): void
    {
        $this->assertInstanceOf(Blacklist::class, $this->blacklist->setRefreshTTL(15));

        $this->assertSame(15, $this->blacklist->getRefreshTTL());

        $this->assertInstanceOf(Blacklist::class, $this->blacklist->setRefreshTTL(null));

        $this->assertNull($this->blacklist->getRefreshTTL());
    }

    public function testKeyNotExistsInPayload(): void
    {
        $this->expectException(TokenInvalidException::class);
        $this->expectExceptionMessageIs('Claim `jti` is missing or invalid in payload for blacklist');

        $this->blacklist->getKey([]);
    }

    public function testStringAndIntegerZeroAreValidBlacklistKeys(): void
    {
        $this->assertSame('0', $this->blacklist->getKey(['jti' => '0']));
        $this->assertSame('0', $this->blacklist->getKey(['jti' => 0]));
    }

    #[DataProvider('invalidBlacklistKeyProvider')]
    public function testInvalidBlacklistKeyShapeIsRejected(mixed $key): void
    {
        $this->expectException(TokenInvalidException::class);
        $this->expectExceptionMessageIs('Claim `jti` is missing or invalid in payload for blacklist');

        $this->blacklist->getKey(['jti' => $key]);
    }

    public static function invalidBlacklistKeyProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'boolean' => [false],
            'float' => [1.5],
            'array' => [[]],
            'object' => [(object) ['id' => 'foo']],
        ];
    }
}
