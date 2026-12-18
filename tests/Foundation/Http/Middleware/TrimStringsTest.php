<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Http\Middleware\TrimStringsTest;

use Hypervel\Foundation\Http\Middleware\TrimStrings;
use Hypervel\Http\Request;
use Hypervel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

class TrimStringsTest extends TestCase
{
    public function testNonStringValuesDoNotCheckExclusions(): void
    {
        $middleware = new TrimStringsTrackingExclusionMatches;
        $data = ['values' => [[0], [false], [null], [1.5], []]];

        $middleware->handle(new Request($data), function (Request $request) use ($data): void {
            $this->assertSame($data, $request->query->all());
        });

        $this->assertSame(0, $middleware->exclusionMatchCount);

        $symfonyRequest = new SymfonyRequest([
            'integer' => 123,
            'boolean' => true,
            'null' => null,
            'string' => ' value ',
        ]);
        $symfonyRequest->server->set('REQUEST_METHOD', 'GET');
        $request = Request::createFromBase($symfonyRequest);

        $middleware->handle($request, function (Request $request) {
            $this->assertSame(123, $request->input('integer'));
            $this->assertTrue($request->input('boolean'));
            $this->assertNull($request->input('null'));
            $this->assertSame('value', $request->input('string'));
        });

        $this->assertSame(1, $middleware->exclusionMatchCount);
    }

    public function testTrimStringsIgnoringExceptAttribute(): void
    {
        $middleware = new TrimStringsWithExceptAttribute;
        $symfonyRequest = new SymfonyRequest([
            'abc' => '  123  ',
            'xyz' => '  456  ',
            'foo' => '  789  ',
            'bar' => '  010  ',
        ]);
        $symfonyRequest->server->set('REQUEST_METHOD', 'GET');
        $request = Request::createFromBase($symfonyRequest);

        $middleware->handle($request, function (Request $request) {
            $this->assertSame('123', $request->input('abc'));
            $this->assertSame('456', $request->input('xyz'));
            $this->assertSame('  789  ', $request->input('foo'));
            $this->assertSame('  010  ', $request->input('bar'));
        });
    }

    public function testTrimStringsSupportsExactAndWildcardExceptAttributes(): void
    {
        $middleware = new TrimStringsWithExactAndWildcardExceptAttributes;
        $symfonyRequest = new SymfonyRequest([
            'exact' => ' exact ',
            'other' => ' other ',
            'users' => [
                ['secret' => ' first ', 'name' => ' Taylor '],
                ['secret' => ' second ', 'name' => ' Abigail '],
            ],
        ]);
        $symfonyRequest->server->set('REQUEST_METHOD', 'GET');
        $request = Request::createFromBase($symfonyRequest);

        $middleware->handle($request, function (Request $request) {
            $this->assertSame(' exact ', $request->input('exact'));
            $this->assertSame('other', $request->input('other'));
            $this->assertSame(' first ', $request->input('users.0.secret'));
            $this->assertSame('Taylor', $request->input('users.0.name'));
            $this->assertSame(' second ', $request->input('users.1.secret'));
            $this->assertSame('Abigail', $request->input('users.1.name'));
        });
    }

    public function testGlobalExceptAppliesToAnExistingMiddlewareInstance(): void
    {
        $middleware = new TrimStrings;
        $input = ['token' => ' value ', 'users' => [['secret' => ' key ', 'name' => ' Taylor ']]];

        $this->assertSame('value', $this->handle($middleware, $input)->input('token'));

        TrimStrings::except(['token', 'users.*.secret']);

        $request = $this->handle($middleware, $input);
        $this->assertSame(' value ', $request->input('token'));
        $this->assertSame(' key ', $request->input('users.0.secret'));
        $this->assertSame('Taylor', $request->input('users.0.name'));
    }

    public function testFlushStateAppliesToAnExistingMiddlewareInstance(): void
    {
        TrimStrings::except('token');
        TrimStrings::except('users.*.secret');

        $middleware = new TrimStrings;
        $input = ['token' => ' value ', 'users' => [['secret' => ' key ']]];

        $this->assertSame($input, $this->handle($middleware, $input)->query->all());

        TrimStrings::flushState();

        $request = $this->handle($middleware, $input);
        $this->assertSame('value', $request->input('token'));
        $this->assertSame('key', $request->input('users.0.secret'));
    }

    public function testInstanceExceptChangesAreUsedBySubsequentRequests(): void
    {
        $middleware = new MutableExceptTrimStrings;

        $this->assertSame('value', $this->handle($middleware, ['token' => ' value '])->input('token'));

        $middleware->setExcept(['token']);

        $this->assertSame(' value ', $this->handle($middleware, ['token' => ' value '])->input('token'));
    }

    public function testTrimStringsNBSP(): void
    {
        $middleware = new TrimStrings;
        $symfonyRequest = new SymfonyRequest([
            // Here has some NBSP, but it still display to space.
            // Please note, do not edit in browser
            'abc' => '   123    ',
            'zwnbsp' => '﻿  ha  ﻿﻿',
            'xyz' => 'だ',
            'foo' => 'ム',
            'bar' => '   だ    ',
            'baz' => '   ム    ',
            'binary' => " \xE9  ",
        ]);
        $symfonyRequest->server->set('REQUEST_METHOD', 'GET');
        $request = Request::createFromBase($symfonyRequest);

        $middleware->handle($request, function (Request $request) {
            $this->assertSame('123', $request->input('abc'));
            $this->assertSame('ha', $request->input('zwnbsp'));
            $this->assertSame('だ', $request->input('xyz'));
            $this->assertSame('ム', $request->input('foo'));
            $this->assertSame('だ', $request->input('bar'));
            $this->assertSame('ム', $request->input('baz'));
            $this->assertSame("\xE9", $request->input('binary'));
        });
    }

    /**
     * Run the middleware for a request with the given input.
     */
    private function handle(TrimStrings $middleware, array $input): Request
    {
        $symfonyRequest = new SymfonyRequest($input);
        $symfonyRequest->server->set('REQUEST_METHOD', 'GET');
        $request = Request::createFromBase($symfonyRequest);

        $middleware->handle($request, fn (Request $request) => $request);

        return $request;
    }
}

class TrimStringsWithExceptAttribute extends TrimStrings
{
    protected array $except = [
        'foo',
        'bar',
    ];
}

class TrimStringsWithExactAndWildcardExceptAttributes extends TrimStrings
{
    protected array $except = [
        'exact',
        'users.*.secret',
    ];
}

class TrimStringsTrackingExclusionMatches extends TrimStrings
{
    public int $exclusionMatchCount = 0;

    /**
     * Determine if the given key should be skipped while counting the check.
     */
    protected function shouldSkip(string $key, array $except): bool
    {
        ++$this->exclusionMatchCount;

        return parent::shouldSkip($key, $except);
    }
}

class MutableExceptTrimStrings extends TrimStrings
{
    /**
     * Set the attributes that should not be trimmed.
     */
    public function setExcept(array $except): void
    {
        $this->except = $except;
    }
}
