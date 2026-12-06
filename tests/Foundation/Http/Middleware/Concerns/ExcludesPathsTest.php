<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Http\Middleware\Concerns;

use Hypervel\Context\RequestContext;
use Hypervel\Foundation\Http\Middleware\Concerns\ExcludesPaths;
use Hypervel\Http\Request;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;

use function array_map;
use function trim;

class ExcludesPathsTest extends TestCase
{
    public function testExcludesPathPatterns(): void
    {
        $excluder = new ExcludesPathsTestExcluder(['up', 'api/*']);

        $this->assertTrue($excluder->check(Request::create('http://example.com/up')));
        $this->assertTrue($excluder->check(Request::create('http://example.com/api/users')));
        $this->assertFalse($excluder->check(Request::create('http://example.com/dashboard')));
    }

    public function testExcludesAbsoluteUrlPatterns(): void
    {
        $excluder = new ExcludesPathsTestExcluder(['http://example.com/admin/*']);

        $this->assertTrue($excluder->check(Request::create('http://example.com/admin/users')));
        $this->assertFalse($excluder->check(Request::create('http://other.com/admin/users')));
    }

    public function testEmptyExclusionListMatchesNothing(): void
    {
        $excluder = new ExcludesPathsTestExcluder([]);

        $this->assertFalse($excluder->check(Request::create('http://example.com/up')));
    }

    public function testUrlAndPathAreResolvedOnceAcrossMultiplePatterns(): void
    {
        $request = CountingRequest::create('http://example.com/api/users');
        $excluder = new ExcludesPathsTestExcluder(['http://other.test/*', '*/missing', 'also-missing', 'api/*']);

        $this->assertTrue($excluder->check($request));
        $this->assertSame(1, $request->fullUrlCalls);
        $this->assertSame(1, $request->decodedPathCalls);
    }

    public function testPathPatternsAreMatchedWithoutBuildingTheFullUrl(): void
    {
        $request = CountingRequest::create('http://example.com/api/users');
        $excluder = new ExcludesPathsTestExcluder(['missing', 'horizon/*', 'api/*']);

        $this->assertTrue($excluder->check($request));
        $this->assertSame(0, $request->fullUrlCalls);
        $this->assertSame(1, $request->decodedPathCalls);
    }

    #[DataProvider('patternProvider')]
    public function testPatternsMatchAsTheFullUrlThenThePathWould(string $pattern): void
    {
        foreach (['http://example.com/up', 'https://example.com/horizon/jobs?page=2', 'http://example.com/'] as $url) {
            $request = Request::create($url);
            $trimmed = $pattern === '/' ? $pattern : trim($pattern, '/');

            $this->assertSame(
                $request->fullUrlIs($trimmed) || $request->is($trimmed),
                (new ExcludesPathsTestExcluder([$pattern]))->check($request),
                "Pattern [{$pattern}] matched [{$url}] differently."
            );
        }
    }

    /**
     * @return array<int, array{string}>
     */
    public static function patternProvider(): array
    {
        return array_map(fn (string $pattern): array => [$pattern], [
            'up', '/', '*/up', 'http:*', 'https:*', 'https://example.com/horizon/*',
            'http://example.com/up', 'https://example.com/horizon/jobs?page=2',
        ]);
    }

    public function testFullUrlMatchDoesNotResolveTheDecodedPath(): void
    {
        $request = CountingRequest::create('http://example.com/admin/users');
        $excluder = new ExcludesPathsTestExcluder(['http://example.com/admin/*']);

        $this->assertTrue($excluder->check($request));
        $this->assertSame(1, $request->fullUrlCalls);
        $this->assertSame(0, $request->decodedPathCalls);
    }

    public function testUntrustedHostIsRejectedEvenWhenThePathIsExcluded(): void
    {
        $request = Request::create('http://evil.com/up');
        RequestContext::set($request);
        Request::setTrustedHosts(['^allowed\.com$']);

        $excluder = new ExcludesPathsTestExcluder(['up']);

        $this->expectException(SuspiciousOperationException::class);

        $excluder->check($request);
    }

    public function testConflictingForwardedHeadersAreRejectedEvenWhenThePathIsExcluded(): void
    {
        foreach (['host', 'proto', 'port'] as $axis) {
            $request = $this->conflictingRequest($axis);
            $excluder = new ExcludesPathsTestExcluder(['up']);

            try {
                $excluder->check($request);

                $this->fail("A conflicting {$axis} header was not rejected.");
            } catch (ConflictingHeadersException $exception) {
                $this->assertInstanceOf(ConflictingHeadersException::class, $exception);
            }
        }
    }

    /**
     * Build a request whose Forwarded and X-Forwarded-* headers disagree on one axis.
     */
    protected function conflictingRequest(string $axis): Request
    {
        $request = Request::create('http://allowed.com/up', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_FORWARDED' => 'for=1.2.3.4;host=allowed.com;proto=https;port=443',
            'HTTP_X_FORWARDED_HOST' => $axis === 'host' ? 'evil.com' : 'allowed.com',
            'HTTP_X_FORWARDED_PROTO' => $axis === 'proto' ? 'http' : 'https',
            'HTTP_X_FORWARDED_PORT' => $axis === 'port' ? '8080' : '443',
        ]);

        RequestContext::set($request);

        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_FORWARDED
            | Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT);

        return $request;
    }
}

class ExcludesPathsTestExcluder
{
    use ExcludesPaths;

    public function __construct(protected array $except = [])
    {
    }

    public function check(Request $request): bool
    {
        return $this->inExceptArray($request);
    }
}

class CountingRequest extends Request
{
    public int $fullUrlCalls = 0;

    public int $decodedPathCalls = 0;

    public function fullUrl(): string
    {
        ++$this->fullUrlCalls;

        return parent::fullUrl();
    }

    public function decodedPath(): string
    {
        ++$this->decodedPathCalls;

        return parent::decodedPath();
    }
}
