<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Repository as CacheRepositoryContract;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationProvider as Provider;
use Hypervel\Fortify\Features;
use Hypervel\Fortify\TwoFactorAuthenticationProvider;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\Fortify\Fixtures\FixedClock;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use OTPHP\TOTP;
use OTPHP\TOTPInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;

use function hash;
use function intdiv;
use function strlen;

class TwoFactorAuthenticationProviderTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    private const int TIMESTAMP = 1234567890;

    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    public function testDefaultSecretLengthIsThirtyTwoBase32Characters(): void
    {
        $provider = $this->provider();

        $this->assertSame(32, strlen($provider->generateSecretKey()));
    }

    public function testCustomSecretLengthIsMeasuredInBase32Characters(): void
    {
        $provider = $this->provider();

        $this->assertSame(16, strlen($provider->generateSecretKey(16)));
    }

    public function testRejectsInvalidSecretLength(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Two-factor authentication secret length must be greater than zero.');

        $this->provider()->generateSecretKey(0);
    }

    public function testFeatureOptionsAreStoredInConfig(): void
    {
        Features::twoFactorAuthentication([
            'confirm' => true,
            'secret-length' => 32,
            'window' => 2,
        ]);

        $this->assertSame([
            'confirm' => true,
            'secret-length' => 32,
            'window' => 2,
        ], Features::options(Features::twoFactorAuthentication()));
    }

    public function testQrCodeUrlMatchesCurrentFortifyShape(): void
    {
        $this->assertSame(
            'otpauth://totp/Hypervel%20Test:taylor%40example.com?secret=ABC123&issuer=Hypervel%20Test&algorithm=SHA1&digits=6&period=30',
            $this->provider()->qrCodeUrl('Hypervel Test', 'taylor@example.com', 'ABC123'),
        );
    }

    public function testQrCodeUrlEncodesReservedCharacters(): void
    {
        $this->assertSame(
            'otpauth://totp/A%20%26%20B%20%2F%20C:x%2By%40example.com?secret=ABC%3D123&issuer=A%20%26%20B%20%2F%20C&algorithm=SHA1&digits=6&period=30',
            $this->provider()->qrCodeUrl('A & B / C', 'x+y@example.com', 'ABC=123'),
        );
    }

    public function testVerifiesCurrentStepCode(): void
    {
        $this->assertTrue($this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP)));
    }

    public function testAcceptsCodesAtConfiguredWindowBoundaries(): void
    {
        Features::twoFactorAuthentication(['window' => 2]);

        $this->assertTrue($this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP - 60)));
        $this->assertTrue($this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP + 60)));
    }

    public function testRejectsCodesOutsideConfiguredWindow(): void
    {
        Features::twoFactorAuthentication(['window' => 2]);

        $this->assertFalse($this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP - 90)));
        $this->assertFalse($this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP + 90)));
    }

    public function testZeroWindowAcceptsOnlyCurrentStep(): void
    {
        Features::twoFactorAuthentication(['window' => 0]);

        $provider = $this->provider();

        $this->assertTrue($provider->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP)));
        $this->assertFalse($provider->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP - 30)));
        $this->assertFalse($provider->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP + 30)));
    }

    public function testRejectsNegativeWindowConfiguration(): void
    {
        Features::twoFactorAuthentication(['window' => -1]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Two-factor authentication window must be greater than or equal to zero.');

        $this->provider()->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP));
    }

    public function testReplayCacheKeyIncludesSecretAndCode(): void
    {
        Features::twoFactorAuthentication(['window' => 1]);

        $firstSecret = 'GBAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $secondSecret = 'QVAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $code = $this->codeAt($firstSecret, self::TIMESTAMP);
        $firstKey = 'fortify.2fa_codes.' . hash('sha256', $firstSecret . '|' . $code);
        $secondKey = 'fortify.2fa_codes.' . hash('sha256', $secondSecret . '|' . $code);
        $timecode = intdiv(self::TIMESTAMP, TOTPInterface::DEFAULT_PERIOD);
        $ttl = 90;
        $cache = Double::for(CacheRepositoryContract::class)->strict();
        $cache->allows('getStore')->returns(new ArrayStore);

        $this->assertSame($code, $this->codeAt($secondSecret, self::TIMESTAMP));
        $this->assertNotSame($firstKey, $secondKey);
        $cache->expects('add')->with($firstKey, $timecode, $ttl)->returns(true);
        $cache->expects('add')->with($secondKey, $timecode, $ttl)->returns(true);

        $provider = $this->provider(cache: $cache);

        $this->assertTrue($provider->verify($firstSecret, $code));
        $this->assertTrue($provider->verify($secondSecret, $code));
    }

    public function testRejectsReplayedCodeForSameSecret(): void
    {
        $this->app->instance(ClockInterface::class, $this->clock(self::TIMESTAMP));
        $provider = $this->app->make(Provider::class);
        $code = $this->codeAt(self::SECRET, self::TIMESTAMP);

        $this->assertTrue($provider->verify(self::SECRET, $code));
        $this->app->make('cache')->store()->flush();
        $this->assertFalse($provider->verify(self::SECRET, $code));
    }

    public function testReplayClaimCannotBeRolledBackAfterVerification(): void
    {
        $provider = $this->provider(cache: $this->app->make('cache')->store('database-coordination'));
        $code = $this->codeAt(self::SECRET, self::TIMESTAMP);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('replay');
        DB::transaction(fn () => $provider->verify(self::SECRET, $code));
    }

    public function testAllowsSameCodeForDifferentSecrets(): void
    {
        $provider = $this->provider(cache: $this->cache());
        $firstSecret = 'GBAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $secondSecret = 'QVAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $code = $this->codeAt($firstSecret, self::TIMESTAMP);

        $this->assertSame($code, $this->codeAt($secondSecret, self::TIMESTAMP));
        $this->assertTrue($provider->verify($firstSecret, $code));
        $this->assertTrue($provider->verify($secondSecret, $code));
    }

    public function testReplayCacheTtlCoversFullAcceptedWindow(): void
    {
        foreach ([0 => 30, 1 => 90, 2 => 150] as $window => $ttl) {
            Features::twoFactorAuthentication(['window' => $window]);

            $cache = Double::for(CacheRepositoryContract::class)->strict();
            $cache->allows('getStore')->returns(new ArrayStore);
            $key = 'fortify.2fa_codes.' . hash('sha256', self::SECRET . '|' . $this->codeAt(self::SECRET, self::TIMESTAMP));
            $timecode = intdiv(self::TIMESTAMP, TOTPInterface::DEFAULT_PERIOD);

            $cache->expects('add')->with($key, $timecode, $ttl)->returns(true);

            $this->assertTrue($this->provider(cache: $cache)->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP)));
        }
    }

    public function testCacheStoreFailurePropagatesOnMatchingCodeAndSkipsCacheForInvalidCode(): void
    {
        $exception = new RuntimeException('Cache unavailable');
        $cache = Double::for(CacheRepositoryContract::class)->strict();
        $cache->allows('getStore')->returns(new ArrayStore);
        $cache->expects('add')->times(1)->throws($exception);

        $provider = $this->provider(cache: $cache);

        $this->assertFalse($provider->verify(self::SECRET, 'invalid'));

        try {
            $provider->verify(self::SECRET, $this->codeAt(self::SECRET, self::TIMESTAMP));
            $this->fail('Expected cache failure to propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
    }

    public function testSecretAndCodeAreHiddenFromExceptionTraces(): void
    {
        $cache = Double::for(CacheRepositoryContract::class)->strict();
        $cache->allows('getStore')->returns(new ArrayStore);
        $cache->expects('add')->times(2)->resolves(fn () => throw new RuntimeException('Cache unavailable'));

        $provider = $this->provider(cache: $cache);
        $code = $this->codeAt(self::SECRET, self::TIMESTAMP);

        $this->assertTraceArgumentsHide(self::SECRET, fn () => $provider->verify(self::SECRET, $code));
        $this->assertTraceArgumentsHide($code, fn () => $provider->verify(self::SECRET, $code));
    }

    public function testGeneratedSecretCanBeVerified(): void
    {
        $provider = $this->provider();
        $secret = $provider->generateSecretKey();

        $this->assertTrue($provider->verify($secret, $this->codeAt($secret, self::TIMESTAMP)));
    }

    public function testOtpLibraryMatchesRfc6238KnownAnswerVectors(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $vectors = [
            59 => '94287082',
            1111111109 => '07081804',
            1111111111 => '14050471',
            1234567890 => '89005924',
            2000000000 => '69279037',
            20000000000 => '65353130',
        ];

        foreach ($vectors as $timestamp => $expectedCode) {
            $this->assertSame(
                $expectedCode,
                TOTP::createFromSecret($secret, $this->clock($timestamp))->withDigits(8)->at($timestamp),
            );
        }
    }

    /**
     * Create a two-factor authentication provider.
     */
    private function provider(?CacheRepositoryContract $cache = null, int $timestamp = self::TIMESTAMP): TwoFactorAuthenticationProvider
    {
        return new TwoFactorAuthenticationProvider($this->clock($timestamp), $cache ?? $this->cache());
    }

    /**
     * Create a fixed clock.
     */
    private function clock(int $timestamp): FixedClock
    {
        return new FixedClock($timestamp);
    }

    /**
     * Create an in-memory cache repository.
     */
    private function cache(): CacheRepositoryContract
    {
        return new CacheRepository(new ArrayStore);
    }

    /**
     * Generate a TOTP code for the given timestamp.
     */
    private function codeAt(string $secret, int $timestamp): string
    {
        return TOTP::createFromSecret($secret, $this->clock($timestamp))->at($timestamp);
    }
}
