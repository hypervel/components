<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use ArgumentCountError;
use ArrayAccess;
use BackedEnum;
use Closure;
use Hypervel\Contracts\Session\Session as SessionContract;
use Hypervel\Contracts\Support\MessageBag;
use Hypervel\Contracts\View\View;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Dumpable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\Tappable;
use Hypervel\Support\Uri;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testing\Concerns\AssertsStatusCodes;
use Hypervel\Testing\Constraints\SeeInHtml;
use Hypervel\Testing\Constraints\SeeInOrder;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponseAssert as PHPUnit;
use JsonException;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function date_default_timezone_get;
use function explode;
use function func_num_args;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function json_encode;
use function ksort;
use function ob_end_clean;
use function ob_get_level;
use function ob_start;
use function preg_match;
use function rawurldecode;
use function str_contains;
use function strtolower;
use function trim;

/**
 * @template TResponse of SymfonyResponse
 *
 * @implements ArrayAccess<array-key, mixed>
 *
 * @mixin TResponse
 * @mixin Response
 */
class TestResponse implements ArrayAccess
{
    use AssertsStatusCodes, Conditionable, Dumpable, Tappable, Macroable {
        __call as macroCall;
    }

    /**
     * The original request.
     */
    public ?Request $baseRequest;

    /**
     * The response to delegate to.
     *
     * @var TResponse
     */
    public $baseResponse;

    /**
     * The collection of logged exceptions for the request.
     *
     * @var Collection<int, mixed>
     */
    public Collection $exceptions;

    /**
     * The streamed content of the response.
     */
    protected ?string $streamedContent = null;

    /**
     * The decoded response JSON.
     */
    protected ?AssertableJsonString $decodedResponseJson = null;

    /**
     * Create a new test response instance.
     *
     * @param TResponse $response
     */
    public function __construct($response, ?Request $request = null)
    {
        $this->baseResponse = $response;
        $this->baseRequest = $request;
        $this->exceptions = new Collection;
    }

    /**
     * Create a new TestResponse from another response.
     *
     * @template R of TResponse
     *
     * @param R $response
     * @return static<R>
     */
    public static function fromBaseResponse($response, ?Request $request = null): static
    {
        return new static($response, $request);
    }

    /**
     * Assert that the response has a successful status code.
     *
     * @return $this
     */
    public function assertSuccessful(): static
    {
        PHPUnit::withResponse($this)->assertTrue(
            $this->isSuccessful(),
            $this->statusMessageWithDetails('>=200, <300', $this->getStatusCode())
        );

        return $this;
    }

    /**
     * Assert that the Precognition request was successful.
     *
     * @return $this
     */
    public function assertSuccessfulPrecognition(): static
    {
        return $this->assertNoContent()->assertHeader('Precognition-Success', 'true');
    }

    /**
     * Assert that the response is a client error.
     *
     * @return $this
     */
    public function assertClientError(): static
    {
        PHPUnit::withResponse($this)->assertTrue(
            $this->isClientError(),
            $this->statusMessageWithDetails('>=400, < 500', $this->getStatusCode())
        );

        return $this;
    }

    /**
     * Assert that the response is a server error.
     *
     * @return $this
     */
    public function assertServerError(): static
    {
        PHPUnit::withResponse($this)->assertTrue(
            $this->isServerError(),
            $this->statusMessageWithDetails('>=500, < 600', $this->getStatusCode())
        );

        return $this;
    }

    /**
     * Assert that the response has the given status code.
     *
     * @return $this
     */
    public function assertStatus(int $status): static
    {
        $message = $this->statusMessageWithDetails($status, $actual = $this->getStatusCode());

        PHPUnit::withResponse($this)->assertSame($status, $actual, $message);

        return $this;
    }

    /**
     * Get an assertion message for a status assertion containing extra details when available.
     */
    protected function statusMessageWithDetails(int|string $expected, int|string $actual): string
    {
        return "Expected response status code [{$expected}] but received {$actual}.";
    }

    /** Assert a redirect and return its original Location header. */
    public function redirectTarget(): string
    {
        $status = $this->getStatusCode();
        $target = in_array($status, [301, 302, 303, 307, 308], true) ? $this->location() : null;
        $this->assertPresent(
            $target,
            "Expected a redirect with one nonblank Location header. Received status {$status}."
        );

        return $target;
    }

    private function location(): ?string
    {
        $lines = $this->headerValues('Location');

        return count($lines) === 1 && trim($lines[0]) !== '' ? $lines[0] : null;
    }

    /**
     * Assert whether the response is redirecting to a given URI.
     *
     * @return $this
     */
    public function assertRedirect(Uri|string|null $uri = null): static
    {
        $location = $this->redirectTarget();

        if ($uri !== null) {
            $this->assertLocationMatches($uri, $location);
        } elseif (func_num_args() > 0) {
            PHPUnit::withResponse($this)->fail('Omit the URI to check for any redirect.');
        }

        return $this;
    }

    /**
     * Assert whether the response is redirecting to a URI that contains the given URI.
     *
     * @return $this
     */
    public function assertRedirectContains(Uri|string $uri): static
    {
        $location = $this->redirectTarget();

        PHPUnit::withResponse($this)->assertTrue(
            Str::contains($location, (string) $uri),
            "Redirect location [{$location}] does not contain [{$uri}]."
        );

        return $this;
    }

    /**
     * Assert whether the response is redirecting back to the previous location.
     *
     * @return $this
     */
    public function assertRedirectBack(): static
    {
        $location = $this->redirectTarget();
        $previous = app('url')->previous();

        // back() rebuilds a same-origin URL, which encodes characters such as the brackets in "filter[status]".
        $this->assertLocationMatches(
            $location !== $previous && $location === (string) Uri::of($previous) ? $location : $previous,
            $location
        );

        return $this;
    }

    /**
     * Assert whether the response is redirecting back to the previous location with the given errors in the session.
     *
     * @param array<array-key, string>|string $keys
     * @return $this
     */
    public function assertRedirectBackWithErrors(array|string $keys = [], ?string $format = null, string $errorBag = 'default'): static
    {
        $this->assertRedirectBack();

        $this->assertSessionHasErrors($keys, $format, $errorBag);

        return $this;
    }

    /**
     * Assert whether the response is redirecting back to the previous location with no errors in the session.
     *
     * @return $this
     */
    public function assertRedirectBackWithoutErrors(): static
    {
        $this->assertRedirectBack();

        $this->assertSessionHasNoErrors();

        return $this;
    }

    /**
     * Assert whether the response is redirecting to a given route.
     *
     * @return $this
     */
    public function assertRedirectToRoute(BackedEnum|string $name, mixed $parameters = []): static
    {
        return $this->assertRedirect(route($name, $parameters));
    }

    /**
     * Assert whether the response is redirecting to a given signed route.
     *
     * @return $this
     */
    public function assertRedirectToSignedRoute(BackedEnum|string $name, mixed $parameters = [], bool $absolute = true): static
    {
        $target = $this->redirectTarget();
        $url = app('url');
        $request = Request::create($url->to($target));

        PHPUnit::withResponse($this)->assertTrue(
            $url->hasValidSignature($request, $absolute),
            'The response is not a redirect to a signed route.'
        );

        $parameters = Arr::wrap($parameters);
        ksort($parameters);

        // Keep signedRoute's query order and literal keys. Parsing changes dots to underscores.
        $query = array_filter(
            explode('&', $request->server->getString('QUERY_STRING')),
            static fn (string $pair): bool => ! in_array(Str::before($pair, '='), ['signature', 'expires'], true)
        );

        PHPUnit::withResponse($this)->assertSame(
            $url->route($name, $parameters),
            $request->url() . ($query === [] ? '' : '?' . implode('&', $query))
        );

        return $this;
    }

    /**
     * Assert whether the response is redirecting to a given controller action.
     *
     * @param array<int, string>|string $name
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function assertRedirectToAction(array|string $name, array $parameters = []): static
    {
        return $this->assertRedirect(action($name, $parameters));
    }

    /** @phpstan-assert !null $value */
    private function assertPresent(mixed $value, string $message): void
    {
        PHPUnit::withResponse($this)->assertNotNull($value, $message);
    }

    /** @return list<string> */
    private function headerValues(string $name): array
    {
        $lines = [];
        foreach ($this->headers->all($name) as $line) {
            if ($line !== null) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Asserts that the response contains the given header and equals the optional value.
     *
     * @return $this
     */
    public function assertHeader(string $headerName, ?string $value = null): static
    {
        $assert = PHPUnit::withResponse($this);
        if (func_num_args() > 1 && $value === null) {
            $assert->fail('Use assertHeaderMissing() to check for an omitted header.');
        }

        $lines = $this->headerValues($headerName);
        $assert->assertNotEmpty($lines, "Header [{$headerName}] not present on response.");
        if ($value !== null) {
            $assert->assertSame(
                [$value],
                $lines,
                "Expected one matching [{$headerName}] header. Use headers->all() for multiple values."
            );
        }

        return $this;
    }

    /**
     * Asserts that the response contains the given header and that its value contains the given string.
     *
     * @return $this
     */
    public function assertHeaderContains(string $headerName, string $value): static
    {
        $assert = PHPUnit::withResponse($this);
        $lines = $this->headerValues($headerName);
        $assert->assertNotEmpty($lines, "Header [{$headerName}] not present on response.");

        $assert->assertTrue(
            array_any($lines, static fn (string $line): bool => Str::contains($line, $value)),
            "Header [{$headerName}] was found, but [" . implode('], [', $lines) . "] does not contain [{$value}]."
        );

        return $this;
    }

    /**
     * Asserts that the response does not contain the given header.
     *
     * @return $this
     */
    public function assertHeaderMissing(string $headerName): static
    {
        if (trim($headerName) === '') {
            PHPUnit::withResponse($this)->fail('Provide a nonblank header name.');
        }

        PHPUnit::withResponse($this)->assertEmpty(
            $this->headerValues($headerName),
            "Unexpected header [{$headerName}] is present on response."
        );

        return $this;
    }

    /**
     * Assert that the current location header matches the given URI.
     *
     * @return $this
     */
    public function assertLocation(Uri|string $uri): static
    {
        $location = $this->location();
        $this->assertPresent($location, 'Expected one nonblank Location header.');
        $this->assertLocationMatches($uri, $location);

        return $this;
    }

    private function assertLocationMatches(Uri|string $uri, string $location): void
    {
        $url = app('url');
        PHPUnit::withResponse($this)->assertSame(
            $url->to((string) $uri),
            $url->to($location)
        );
    }

    /**
     * Assert that the response offers a file download.
     *
     * @return $this
     */
    public function assertDownload(?string $filename = null): static
    {
        $assert = PHPUnit::withResponse($this);
        $lines = $this->headerValues('Content-Disposition');
        $assert->assertCount(1, $lines, 'Expected one Content-Disposition header.');
        $parts = explode(';', $lines[0], 2);
        $assert->assertSame('attachment', strtolower(trim($parts[0])), 'Response does not offer a file download.');

        if (func_num_args() === 0) {
            return $this;
        }

        if ($filename === null) {
            $assert->fail('Omit the filename to check for any download.');
        }

        $parameters = HeaderUtils::combine(HeaderUtils::split($parts[1] ?? '', ';='));
        $actual = $parameters['filename'] ?? null;

        if (isset($parameters['filename*'])) {
            $extended = $parameters['filename*'];
            $segments = is_string($extended) ? explode("'", $extended, 3) : [];
            $assert->assertCount(3, $segments, 'Invalid extended download filename.');
            $assert->assertSame('utf-8', strtolower($segments[0]), 'Unsupported download filename charset.');
            $actual = rawurldecode($segments[2]);
        }

        $assert->assertSame($filename, $actual, 'Download filename does not match Content-Disposition.');

        return $this;
    }

    /**
     * @return $this
     */
    public function assertPlainCookie(string $cookieName, ?string $value = null): static
    {
        return $this->assertCookieValue($cookieName, $value, func_num_args() > 1, decrypt: false);
    }

    /**
     * @return $this
     */
    public function assertCookie(string $cookieName, ?string $value = null): static
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Use assertPlainCookie() for plain cookies.');
        }

        return $this->assertCookieValue($cookieName, $value, func_num_args() > 1, decrypt: $value !== null);
    }

    /** @return $this */
    private function assertCookieValue(string $name, ?string $value, bool $compare, bool $decrypt): static
    {
        $cookie = $this->getCookie($name, $decrypt);
        $assert = PHPUnit::withResponse($this);
        if (! $compare || $cookie === null) {
            $assert->assertNotNull($cookie, "Cookie [{$name}] not present on response.");
        } else {
            $assert->assertSame($value, $cookie->getValue(), "Cookie [{$name}] has an unexpected value.");
        }

        return $this;
    }

    /**
     * Asserts that the response contains the given cookie and is expired.
     *
     * @return $this
     */
    public function assertCookieExpired(string $cookieName): static
    {
        $this->assertPresent(
            $cookie = $this->getCookie($cookieName, false),
            "Cookie [{$cookieName}] not present on response."
        );

        $expiresTime = $cookie->getExpiresTime();
        $expiresAt = CarbonImmutable::createFromTimestamp($expiresTime, date_default_timezone_get());

        PHPUnit::withResponse($this)->assertTrue(
            $expiresTime !== 0 && $expiresAt->isPast(),
            "Cookie [{$cookieName}] is not expired, it expires at [{$expiresAt}]."
        );

        return $this;
    }

    /**
     * Asserts that the response contains the given cookie and is not expired.
     *
     * @return $this
     */
    public function assertCookieNotExpired(string $cookieName): static
    {
        $this->assertPresent(
            $cookie = $this->getCookie($cookieName, false),
            "Cookie [{$cookieName}] not present on response."
        );

        $expiresTime = $cookie->getExpiresTime();
        $expiresAt = CarbonImmutable::createFromTimestamp($expiresTime, date_default_timezone_get());

        PHPUnit::withResponse($this)->assertTrue(
            $expiresTime === 0 || $expiresAt->isFuture(),
            "Cookie [{$cookieName}] is expired, it expired at [{$expiresAt}]."
        );

        return $this;
    }

    /**
     * Asserts that the response does not contain the given cookie.
     *
     * @return $this
     */
    public function assertCookieMissing(string $cookieName): static
    {
        if (trim($cookieName) === '') {
            PHPUnit::withResponse($this)->fail('Provide a nonblank cookie name.');
        }

        PHPUnit::withResponse($this)->assertNull(
            $this->getCookie($cookieName, false),
            "Cookie [{$cookieName}] is present on response."
        );

        return $this;
    }

    public function getCookie(string $cookieName, bool $decrypt = true): ?Cookie
    {
        if (func_num_args() > 2) {
            throw new ArgumentCountError('Cookies contain strings. Use getCookie($name, decrypt: false) for the raw value.');
        }

        foreach ($this->headers->getCookies() as $cookie) {
            if ($cookie->getName() !== $cookieName) {
                continue;
            }

            $value = $cookie->getValue();
            if (! $decrypt || $value === null) {
                return $cookie;
            }

            $encrypter = app('encrypter');
            $decrypted = CookieValuePrefix::validate($cookieName, $encrypter->decryptString($value), $encrypter->getAllKeys());
            if ($decrypted === null) {
                PHPUnit::withResponse($this)->fail("Cookie [{$cookieName}] was not encrypted for this name. Use decrypt: false for the raw value.");
            }

            return $cookie->withValue($decrypted);
        }

        return null;
    }

    /**
     * Assert that the given string matches the response content.
     *
     * @return $this
     */
    public function assertContent(string $value): static
    {
        PHPUnit::withResponse($this)->assertSame($value, $this->getContent());

        return $this;
    }

    /**
     * Assert that the response was streamed.
     *
     * @return $this
     */
    public function assertStreamed(): static
    {
        PHPUnit::withResponse($this)->assertTrue(
            $this->isStreamedResponse(),
            'Expected the response to be streamed, but it wasn\'t.'
        );

        return $this;
    }

    /**
     * Assert that the response was not streamed.
     *
     * @return $this
     */
    public function assertNotStreamed(): static
    {
        PHPUnit::withResponse($this)->assertTrue(
            ! $this->isStreamedResponse(),
            'Response was unexpectedly streamed.'
        );

        return $this;
    }

    /**
     * Assert that the given string matches the streamed response content.
     *
     * @return $this
     */
    public function assertStreamedContent(string $value): static
    {
        PHPUnit::withResponse($this)->assertSame($value, $this->streamedContent());

        return $this;
    }

    /**
     * Assert that the given array matches the streamed JSON response content.
     *
     * @param array<array-key, mixed> $value
     * @return $this
     *
     * @throws JsonException
     */
    public function assertStreamedJsonContent(array $value): static
    {
        return $this->assertStreamedContent(json_encode($value, JSON_THROW_ON_ERROR));
    }

    /**
     * Assert that the given string or array of strings are contained within the response.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertSee(array|string $value, bool $escape = true): static
    {
        PHPUnit::withResponse($this)->assertSubstrings($this->getContent(), $value, $escape);

        return $this;
    }

    /**
     * Assert that the given HTML string or array of HTML strings are contained within the response.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertSeeHtml(array|string $value): static
    {
        return $this->assertSee($value, false);
    }

    /**
     * Assert that the given strings are contained in order within the response.
     *
     * @param list<string> $values
     * @return $this
     */
    public function assertSeeInOrder(array $values, bool $escape = true): static
    {
        $values = $escape ? array_map(e(...), $values) : $values;

        PHPUnit::withResponse($this)->assertThat($values, new SeeInOrder($this->getContent()));

        return $this;
    }

    /**
     * Assert that the given HTML strings are contained in order within the response.
     *
     * @param list<string> $values
     * @return $this
     */
    public function assertSeeHtmlInOrder(array $values): static
    {
        return $this->assertSeeInOrder($values, false);
    }

    /**
     * Assert that the given string or array of strings are contained within the response text.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertSeeText(array|string $value, bool $escape = true): static
    {
        $value = Arr::wrap($value);

        $values = $escape ? array_map(e(...), $value) : $value;

        PHPUnit::withResponse($this)->assertThat($values, new SeeInHtml($this->getContent()));

        return $this;
    }

    /**
     * Assert that the given strings are contained in order within the response text.
     *
     * @param list<string> $values
     * @return $this
     */
    public function assertSeeTextInOrder(array $values, bool $escape = true): static
    {
        $values = $escape ? array_map(e(...), $values) : $values;

        PHPUnit::withResponse($this)->assertThat($values, new SeeInHtml($this->getContent(), true));

        return $this;
    }

    /**
     * Assert that the given string or array of strings are not contained within the response.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertDontSee(array|string $value, bool $escape = true): static
    {
        PHPUnit::withResponse($this)->assertSubstrings($this->getContent(), $value, $escape, negate: true);

        return $this;
    }

    /**
     * Assert that the given HTML string or array of HTML strings are not contained within the response.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertDontSeeHtml(array|string $value): static
    {
        return $this->assertDontSee($value, false);
    }

    /**
     * Assert that the given string or array of strings are not contained within the response text.
     *
     * @param list<string>|string $value
     * @return $this
     */
    public function assertDontSeeText(array|string $value, bool $escape = true): static
    {
        $value = Arr::wrap($value);

        $values = $escape ? array_map(e(...), $value) : $value;

        PHPUnit::withResponse($this)->assertThat($values, new SeeInHtml($this->getContent(), negate: true));

        return $this;
    }

    /**
     * Assert that the response is a superset of the given JSON.
     *
     * @param array<array-key, mixed>|callable $value
     * @return $this
     */
    public function assertJson(array|callable $value): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('assertJson() always compares values strictly.');
        }

        $json = $this->assertableJson();

        if (is_array($value)) {
            $json->assertSubset($value);
        } else {
            $assert = AssertableJson::fromAssertableJsonString($json);

            $value($assert);

            if (Arr::isAssoc($assert->toArray())) {
                $assert->interacted();
            }
        }

        return $this;
    }

    /**
     * Assert that the expected value and type exists at the given path in the response.
     *
     * @return $this
     */
    public function assertJsonPath(string $path, mixed $expect): static
    {
        $this->assertableJson()->assertPath($path, $expect);

        return $this;
    }

    /**
     * Assert that the expected values and types exist at the given paths in the response.
     *
     * @param array<string, mixed> $paths
     * @return $this
     */
    public function assertJsonPaths(array $paths): static
    {
        PHPUnit::assertNotEmpty($paths, 'Provide at least one JSON path.');

        foreach ($paths as $path => $expected) {
            $this->assertJsonPath($path, $expected);
        }

        return $this;
    }

    /**
     * Assert that the given paths in the response contain all of the expected values without looking at the order.
     *
     * @param array<string, array<array-key, mixed>> $paths
     * @return $this
     */
    public function assertJsonPathsCanonicalizing(array $paths): static
    {
        PHPUnit::assertNotEmpty($paths, 'Provide at least one JSON path.');

        foreach ($paths as $path => $expected) {
            $this->assertJsonPathCanonicalizing($path, $expected);
        }

        return $this;
    }

    /**
     * Assert that the given path in the response contains all of the expected values without looking at the order.
     *
     * @param array<array-key, mixed> $expect
     * @return $this
     */
    public function assertJsonPathCanonicalizing(string $path, array $expect): static
    {
        $this->assertableJson()->assertPathCanonicalizing($path, $expect);

        return $this;
    }

    /**
     * Assert that the response has the exact given JSON.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function assertExactJson(array $data): static
    {
        $this->assertableJson()->assertExact($data);

        return $this;
    }

    /**
     * Assert that the response has the similar JSON as given.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function assertSimilarJson(array $data): static
    {
        $this->assertableJson()->assertSimilar($data);

        return $this;
    }

    /**
     * Assert that the response contains the given JSON fragments.
     *
     * @param array<int, array<array-key, mixed>> $data
     * @return $this
     */
    public function assertJsonFragments(array $data): static
    {
        PHPUnit::assertNotEmpty($data, 'Provide at least one JSON fragment.');

        foreach ($data as $fragment) {
            $this->assertJsonFragment($fragment);
        }

        return $this;
    }

    /**
     * Assert that the response contains the given JSON fragment.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function assertJsonFragment(array $data): static
    {
        $this->assertableJson()->assertFragment($data);

        return $this;
    }

    /**
     * Assert that the response does not contain the given JSON fragment.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function assertJsonMissing(array $data): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('Use assertJsonMissingExact() to reject a complete fragment.');
        }

        $this->assertableJson()->assertMissing($data);

        return $this;
    }

    /**
     * Assert that the response does not contain the exact JSON fragment.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function assertJsonMissingExact(array $data): static
    {
        $this->assertableJson()->assertMissingExact($data);

        return $this;
    }

    /**
     * Assert that the response does not contain the given path.
     *
     * @return $this
     */
    public function assertJsonMissingPath(string $path): static
    {
        $this->assertableJson()->assertMissingPath($path);

        return $this;
    }

    /**
     * Assert that the response does not contain the given paths.
     *
     * @param list<string> $paths
     * @return $this
     */
    public function assertJsonMissingPaths(array $paths): static
    {
        PHPUnit::assertNotEmpty($paths, 'Provide at least one JSON path.');

        foreach ($paths as $path) {
            $this->assertJsonMissingPath($path);
        }

        return $this;
    }

    /**
     * @param array<array-key, mixed> $structure
     * @return $this
     */
    public function assertJsonStructure(array $structure): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError("Nest child keys in the structure, for example ['data' => ['id']].");
        }

        $this->assertableJson()->assertStructure($structure);

        return $this;
    }

    /**
     * @param array<array-key, mixed> $structure
     * @return $this
     */
    public function assertExactJsonStructure(array $structure): static
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError("Nest child keys in the structure, for example ['data' => ['id']].");
        }

        $this->assertableJson()->assertStructure($structure, exact: true);

        return $this;
    }

    /**
     * Assert that the response JSON has the expected count of items at the given key.
     *
     * @return $this
     */
    public function assertJsonCount(int $count, ?string $key = null): static
    {
        $this->assertableJson()->assertCount($count, $key);

        return $this;
    }

    /**
     * Assert that the response has the given JSON validation errors.
     *
     * @param array<array-key, mixed>|string $errors
     * @return $this
     */
    public function assertJsonValidationErrors(array|string $errors, string $responseKey = 'errors'): static
    {
        return $this->assertValidationErrors($this->jsonErrors($responseKey), Arr::wrap($errors), 'in the response');
    }

    /**
     * Assert that the response has the given JSON validation errors but does not have any other JSON validation errors.
     *
     * @param array<array-key, mixed>|string $errors
     * @return $this
     */
    public function assertOnlyJsonValidationErrors(array|string $errors, string $responseKey = 'errors'): static
    {
        return $this->assertValidationErrors($this->jsonErrors($responseKey), Arr::wrap($errors), 'in the response', only: true);
    }

    /**
     * Assert the response has any JSON validation errors for the given key.
     *
     * @return $this
     */
    public function assertJsonValidationErrorFor(string $key, string $responseKey = 'errors'): static
    {
        return $this->assertJsonValidationErrors([$key], $responseKey);
    }

    /**
     * Assert that the response has no JSON validation errors for the given keys.
     *
     * @param null|array<int, string>|string $keys
     * @return $this
     */
    public function assertJsonMissingValidationErrors(array|string|null $keys = null, string $responseKey = 'errors'): static
    {
        $errors = $this->getContent() === '' ? [] : $this->jsonErrors($responseKey);

        return $this->assertNoValidationErrors($errors, Arr::wrap($keys));
    }

    /** @return array<array-key, mixed> */
    private function jsonErrors(string $responseKey): array
    {
        $errors = Arr::get($this->json(), $responseKey, []);
        if (! is_array($errors)) {
            PHPUnit::withResponse($this)->fail("Expected a validation error map at [{$responseKey}].");
        }

        return $errors;
    }

    /**
     * Assert that the given key is a JSON array.
     *
     * @return $this
     */
    public function assertJsonIsArray(?string $key = null): static
    {
        $this->assertableJson()->assertIsArray($key);

        return $this;
    }

    /**
     * Assert that the given key is a JSON object.
     *
     * @return $this
     */
    public function assertJsonIsObject(?string $key = null): static
    {
        $this->assertableJson()->assertIsObject($key);

        return $this;
    }

    /**
     * Validate the decoded response JSON.
     *
     * @throws Throwable
     */
    protected function assertableJson(): AssertableJsonString
    {
        if ($this->decodedResponseJson !== null) {
            return $this->decodedResponseJson;
        }

        $content = $this->getContent();

        try {
            return $this->decodedResponseJson = new AssertableJsonString($content);
        } catch (JsonException) {
            if ($exception = $this->exception ?? null) {
                throw $exception;
            }

            PHPUnit::withResponse($this)->fail('Invalid JSON was returned from the route.');
        }
    }

    /**
     * Return the decoded response JSON.
     */
    public function json(?string $key = null): mixed
    {
        return $this->assertableJson()->json($key);
    }

    /**
     * Assert that the response view equals the given value.
     *
     * @return $this
     */
    public function assertViewIs(string $value): static
    {
        $this->ensureResponseHasView();

        PHPUnit::withResponse($this)->assertSame($value, $this->original->name());

        return $this;
    }

    /**
     * Assert that the response view has a given piece of bound data.
     *
     * @param array<array-key, mixed>|string $key
     * @return $this
     */
    public function assertViewHas(array|string $key, mixed $value = null): static
    {
        $this->ensureResponseHasView();
        PHPUnit::withResponse($this)->assertViewBindings($this->original->gatherData(), $key, $value, func_num_args() > 1);

        return $this;
    }

    /**
     * Get a piece of data from the original view.
     */
    public function viewData(?string $key = null): mixed
    {
        $this->ensureResponseHasView();

        $data = $this->original->gatherData();

        if ($key === null) {
            return $data;
        }

        if (! array_key_exists($key, $data)) {
            PHPUnit::withResponse($this)->fail("View has no top-level key [{$key}].");
        }

        return $data[$key];
    }

    /**
     * Assert that the response view is missing a piece of bound data.
     *
     * @return $this
     */
    public function assertViewMissing(string $key): static
    {
        $this->ensureResponseHasView();

        PHPUnit::withResponse($this)->assertFalse(Arr::has($this->original->gatherData(), $key), "View has unexpected key [{$key}].");

        return $this;
    }

    /**
     * Ensure that the response has a view as its original content.
     *
     * @phpstan-assert View $this->original
     * @return $this
     */
    protected function ensureResponseHasView(): static
    {
        if (! $this->responseHasView()) {
            return PHPUnit::withResponse($this)->fail('The response is not a view.');
        }

        return $this;
    }

    /**
     * Determine if the original response is a view.
     *
     * @phpstan-assert-if-true View $this->original
     */
    protected function responseHasView(): bool
    {
        return isset($this->original) && $this->original instanceof View;
    }

    /**
     * Assert that the given keys do not have validation errors.
     *
     * @param null|array<int, string>|string $keys
     * @return $this
     */
    public function assertValid(array|string|null $keys = null, string $errorBag = 'default', string $responseKey = 'errors'): static
    {
        if ($this->hasJsonContentType()) {
            return $this->assertJsonMissingValidationErrors($keys, $responseKey);
        }

        if ($keys === null || $keys === []) {
            return $this->assertSessionDoesntHaveErrors(errorBag: $errorBag);
        }

        return $this->assertNoValidationErrors($this->sessionErrorBag($errorBag)->getMessages(), Arr::wrap($keys));
    }

    /**
     * Assert that the response has the given validation errors.
     *
     * @param null|array<array-key, mixed>|string $errors
     * @return $this
     */
    public function assertInvalid(array|string|null $errors = null, string $errorBag = 'default', string $responseKey = 'errors'): static
    {
        if ($this->hasJsonContentType()) {
            return $this->assertJsonValidationErrors($errors ?? [], $responseKey);
        }

        if ($errors === null || $errors === []) {
            return $this->assertSessionHasErrors(errorBag: $errorBag);
        }

        return $this->assertValidationErrors($this->sessionErrorBag($errorBag)->getMessages(), Arr::wrap($errors), 'in session');
    }

    /**
     * Assert that the response has the given validation errors but does not have any other validation errors.
     *
     * @param null|array<array-key, mixed>|string $errors
     * @return $this
     */
    public function assertOnlyInvalid(array|string|null $errors = null, string $errorBag = 'default', string $responseKey = 'errors'): static
    {
        if ($this->hasJsonContentType()) {
            return $this->assertOnlyJsonValidationErrors($errors ?? [], $responseKey);
        }

        return $this->assertValidationErrors($this->sessionErrorBag($errorBag)->getMessages(), Arr::wrap($errors), 'in session', only: true);
    }

    /**
     * @param array<array-key, mixed> $actual
     * @param array<array-key, mixed> $expected
     * @return $this
     */
    private function assertValidationErrors(array $actual, array $expected, string $location, bool $only = false): static
    {
        $assert = PHPUnit::withResponse($this);
        $assert->assertNotEmpty($expected, 'No validation errors were provided.');

        $fields = [];
        foreach ($expected as $key => $value) {
            $field = is_int($key) ? $value : $key;
            if (! is_string($field)) {
                $assert->fail('List field names or provide message fragments keyed by field name.');
            }

            $assert->assertArrayHasKey($field, $actual, "Failed to find a validation error {$location} for key: '{$field}'");
            if ($only) {
                $fields[$field] = true;
            }
            $messages = Arr::wrap($actual[$field]);
            $assert->assertNotEmpty($messages, "Expected a validation error for [{$field}].");
            foreach ($messages as $message) {
                if (! is_string($message) || $message === '') {
                    $assert->fail("Expected a nonempty string validation error for [{$field}].");
                }
            }

            if (is_int($key)) {
                continue;
            }

            $fragments = Arr::wrap($value);
            $assert->assertNotEmpty($fragments, "Provide validation message fragments for [{$field}].");
            foreach ($fragments as $fragment) {
                if (! is_string($fragment) || $fragment === '') {
                    $assert->fail("Provide nonempty validation message fragments for [{$field}].");
                }

                $assert->assertTrue(
                    array_any($messages, static fn (string $message): bool => str_contains($message, $fragment)),
                    "Failed to find a validation error for key and message: '{$field}' => '{$fragment}'"
                );
            }
        }

        if ($only) {
            $unexpected = array_diff_key($actual, $fields);
            $assert->assertSame([], $unexpected, "Response has unexpected validation errors: '" . implode("', '", array_keys($unexpected)) . "'");
        }

        return $this;
    }

    /**
     * @param array<array-key, mixed> $errors
     * @param array<int, string> $keys
     * @return $this
     */
    private function assertNoValidationErrors(array $errors, array $keys): static
    {
        $assert = PHPUnit::withResponse($this);
        if ($keys === []) {
            $assert->assertSame([], $errors, 'Response has unexpected validation errors.');

            return $this;
        }

        foreach ($keys as $key) {
            $assert->assertArrayNotHasKey($key, $errors, "Found unexpected validation error for key: '{$key}'");
        }

        return $this;
    }

    /**
     * Assert that the session has a given value.
     *
     * @param array<array-key, mixed>|string $key
     * @return $this
     */
    public function assertSessionHas(array|string $key, mixed $value = null): static
    {
        return $this->assertSessionValues($this->session()->get(...), $key, $value, func_num_args() > 1);
    }

    /**
     * @param array<array-key, mixed>|string $key
     * @return $this
     */
    public function assertSessionHasInput(array|string $key, mixed $value = null): static
    {
        return $this->assertSessionValues($this->session()->getOldInput(...), $key, $value, func_num_args() > 1);
    }

    /**
     * @param Closure(string, mixed): mixed $read
     * @param array<array-key, mixed>|string $key
     * @return $this
     */
    private function assertSessionValues(Closure $read, array|string $key, mixed $value, bool $compare): static
    {
        $assert = PHPUnit::withResponse($this);
        if ($key === []) {
            $assert->fail('Provide at least one session key.');
        }
        if ($compare && is_array($key)) {
            $assert->fail('Put expected session values in the array as key => value pairs.');
        }

        $missing = new stdClass;
        $expectedScalars = $actualScalars = [];
        $expectedStructures = $actualStructures = [];

        foreach ((array) $key as $name => $expectation) {
            if (is_int($name)) {
                if (! is_string($expectation)) {
                    $assert->fail('List session keys as strings or use key => value for comparisons.');
                }

                $name = $expectation;
                $expectation = $value;
                $checkValue = $compare;
            } else {
                $checkValue = true;
            }

            $stored = $read($name, $missing);
            $assert->assertNotSame($missing, $stored, "Session is missing expected key [{$name}].");

            if (! $checkValue) {
                continue;
            }

            if ($expectation instanceof Closure) {
                $assert->assertTrue($expectation($stored), "Session value at [{$name}] failed the given predicate.");
            } elseif (is_array($expectation) || is_object($expectation)) {
                $expectedStructures[$name] = $expectation;
                $actualStructures[$name] = $stored;
            } else {
                $expectedScalars[$name] = $expectation;
                $actualScalars[$name] = $stored;
            }
        }

        if ($expectedScalars !== []) {
            $assert->assertSame($expectedScalars, $actualScalars);
        }

        if ($expectedStructures !== []) {
            $assert->assertEquals($expectedStructures, $actualStructures);
        }

        return $this;
    }

    /**
     * @param list<string>|string $key
     * @return $this
     */
    public function assertSessionMissingInput(array|string $key): static
    {
        return $this->assertMissingSessionValues($this->session()->getOldInput(...), $key);
    }

    /**
     * Assert that the session has the given errors.
     *
     * @param array<array-key, string>|string $keys
     * @return $this
     */
    public function assertSessionHasErrors(array|string $keys = [], ?string $format = null, string $errorBag = 'default'): static
    {
        $keys = (array) $keys;
        $errors = $this->sessionErrorBag($errorBag, required: true);

        foreach ($keys as $key => $value) {
            if (is_int($key)) {
                PHPUnit::withResponse($this)->assertTrue($errors->has($value), "Session missing error: {$value}");
            } else {
                PHPUnit::withResponse($this)->assertContains($value, $errors->get($key, $format));
            }
        }

        return $this;
    }

    /**
     * Assert that the session is missing the given errors.
     *
     * @param array<array-key, string>|string $keys
     * @return $this
     */
    public function assertSessionDoesntHaveErrors(array|string $keys = [], ?string $format = null, string $errorBag = 'default'): static
    {
        $errors = $this->sessionErrorBag($errorBag);
        if ($keys === []) {
            PHPUnit::withResponse($this)->assertFalse($errors->any(), "Session bag [{$errorBag}] has unexpected errors.");

            return $this;
        }

        foreach ((array) $keys as $key => $value) {
            if (is_int($key)) {
                PHPUnit::withResponse($this)->assertFalse($errors->has($value), "Session has unexpected error: {$value}");
            } else {
                PHPUnit::withResponse($this)->assertNotContains($value, $errors->get($key, $format));
            }
        }

        return $this;
    }

    /**
     * Assert that the session has no errors.
     *
     * @return $this
     */
    public function assertSessionHasNoErrors(): static
    {
        $errors = $this->session()->get('errors');
        if (! $errors instanceof ViewErrorBag) {
            PHPUnit::withResponse($this)->assertTrue($errors === null || $errors === [] || $errors === '', 'Session has unexpected errors.');

            return $this;
        }

        $messages = [];
        foreach ($errors->getBags() as $name => $bag) {
            if ($bag->any()) {
                $messages[$name] = $bag->all();
            }
        }

        PHPUnit::withResponse($this)->assertSame([], $messages, $messages === [] ? '' : 'Session has unexpected errors: ' . Json::encode($messages, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));

        return $this;
    }

    /**
     * Assert that the session has the given errors.
     *
     * @param array<array-key, string>|string $keys
     * @return $this
     */
    public function assertSessionHasErrorsIn(string $errorBag, array|string $keys = [], ?string $format = null): static
    {
        return $this->assertSessionHasErrors($keys, $format, $errorBag);
    }

    /**
     * @param array<int, string>|string $key
     * @return $this
     */
    public function assertSessionMissing(array|string $key, mixed $value = null): static
    {
        return $this->assertMissingSessionValues($this->session()->get(...), $key, $value, func_num_args() > 1);
    }

    /**
     * @param Closure(string, mixed): mixed $read
     * @param array<int, string>|string $key
     * @return $this
     */
    private function assertMissingSessionValues(Closure $read, array|string $key, mixed $value = null, bool $compare = false): static
    {
        $assert = PHPUnit::withResponse($this);
        if ($key === []) {
            $assert->fail('Provide at least one session key.');
        }

        $missing = new stdClass;
        foreach ((array) $key as $index => $name) {
            if (! is_int($index) || ! is_string($name)) {
                $assert->fail('Pass a list of string keys. For session value checks, use assertSessionMissing($key, $value).');
            }

            $actual = $read($name, $missing);
            if (! $compare || $actual === $missing) {
                $assert->assertSame($missing, $actual, "Session has unexpected key [{$name}].");
            } elseif ($value instanceof Closure) {
                $assert->assertFalse($value($actual), "Session value at [{$name}] matched the given predicate.");
            } elseif (is_array($value) || is_object($value)) {
                $assert->assertNotEquals($value, $actual, "Unexpected session value at [{$name}].");
            } else {
                $assert->assertNotSame($value, $actual, "Unexpected session value at [{$name}].");
            }
        }

        return $this;
    }

    private function sessionErrorBag(string $name, bool $required = false): MessageBag
    {
        $errors = $this->session()->get('errors') ?? new ViewErrorBag;
        if (! $errors instanceof ViewErrorBag) {
            PHPUnit::withResponse($this)->fail('Expected a ViewErrorBag in the session.');
        }

        $bag = $errors->getBag($name);
        if ($required) {
            PHPUnit::withResponse($this)->assertTrue($bag->any(), "Expected validation errors in session bag [{$name}].");
        }

        return $bag;
    }

    /**
     * Get the current session store.
     */
    protected function session(): SessionContract
    {
        return app('session.store');
    }

    /**
     * Determine if the response has a JSON content type.
     */
    public function hasJsonContentType(): bool
    {
        $type = trim(Str::before((string) $this->baseResponse->headers->get('Content-Type'), ';'));

        return preg_match('~^[^/\s]+/(?:[^/\s]+\+)?json$~iD', $type) === 1;
    }

    /**
     * Dump the headers from the response and end the script.
     */
    public function ddHeaders(): never
    {
        $this->dumpHeaders();

        exit(1);
    }

    /**
     * Dump the body of the response and end the script.
     */
    public function ddBody(?string $key = null): never
    {
        $content = $this->content();

        if (Json::validate($content)) {
            $this->ddJson($key);
        }

        dd($content);
    }

    /**
     * Dump the JSON payload from the response and end the script.
     */
    public function ddJson(?string $key = null): never
    {
        dd($this->json($key));
    }

    /**
     * Dump the session from the response and end the script.
     *
     * @param array<int, string>|string $keys
     */
    public function ddSession(array|string $keys = []): never
    {
        $this->dumpSession($keys);

        exit(1);
    }

    /**
     * Dump the content from the response.
     *
     * @return $this
     */
    public function dump(?string $key = null): static
    {
        $content = $this->getContent();

        try {
            // Keep JSON objects distinct from arrays in debug output.
            $content = Json::decode($content, assoc: false);
        } catch (JsonException) {
            // Invalid response bodies are still useful when dumped verbatim.
        }

        if (! is_null($key)) {
            dump(data_get($content, $key));
        } else {
            dump($content);
        }

        return $this;
    }

    /**
     * Dump the headers from the response.
     *
     * @return $this
     */
    public function dumpHeaders(): static
    {
        dump($this->headers->all());

        return $this;
    }

    /**
     * Dump the session from the response.
     *
     * @param array<int, string>|string $keys
     * @return $this
     */
    public function dumpSession(array|string $keys = []): static
    {
        $keys = (array) $keys;

        if (empty($keys)) {
            dump($this->session()->all());
        } else {
            dump($this->session()->only($keys));
        }

        return $this;
    }

    /**
     * Get the response content.
     */
    public function getContent(): string
    {
        $content = $this->baseResponse->getContent();

        // Symfony uses false when stream and file response content must be captured during send.
        return $content === false ? $this->streamedContent() : $content;
    }

    /**
     * Get the streamed content from the response.
     */
    public function streamedContent(): string
    {
        if (! is_null($this->streamedContent)) {
            return $this->streamedContent;
        }

        if (! $this->isStreamedResponse()
            && ! $this->baseResponse instanceof BinaryFileResponse) {
            PHPUnit::withResponse($this)->fail('The response is not a streamed response.');
        }

        if ($this->baseResponse instanceof StreamedResponse
            && $this->baseRequest?->isMethod('HEAD')) {
            return $this->streamedContent = '';
        }

        $level = ob_get_level();
        $content = '';

        ob_start(function (string $buffer) use (&$content): string {
            $content .= $buffer;

            return '';
        });

        try {
            $this->sendContent();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            // A stream that throws keeps what it wrote before failing.
            $this->streamedContent = $content;
        }

        return $content;
    }

    /**
     * Determine if the response is a streamed response.
     */
    protected function isStreamedResponse(): bool
    {
        return $this->baseResponse instanceof StreamedResponse;
    }

    /**
     * Set the previous exceptions on the response.
     *
     * @param Collection<int, mixed> $exceptions
     * @return $this
     */
    public function withExceptions(Collection $exceptions): static
    {
        $this->exceptions = $exceptions;

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically access base response parameters.
     */
    public function __get(string $key): mixed
    {
        return $this->baseResponse->{$key};
    }

    /**
     * Proxy isset() checks to the underlying base response.
     */
    public function __isset(string $key): bool
    {
        return isset($this->baseResponse->{$key});
    }

    /**
     * Determine if the given offset exists.
     */
    public function offsetExists(mixed $offset): bool
    {
        return $this->responseHasView()
            ? isset($this->original->gatherData()[$offset])
            : isset($this->json()[$offset]);
    }

    /**
     * Get the value for a given offset.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->responseHasView()
            ? $this->viewData($offset)
            : $this->json()[$offset];
    }

    /**
     * Set the value at the given offset.
     *
     * @throws LogicException
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Unset the value at the given offset.
     *
     * @throws LogicException
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Handle dynamic calls into macros or pass missing methods to the base response.
     *
     * @param array<array-key, mixed> $args
     */
    public function __call(string $method, array $args): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $args);
        }

        return $this->baseResponse->{$method}(...$args);
    }
}
