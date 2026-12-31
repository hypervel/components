<?php

declare(strict_types=1);

namespace Hypervel\Inertia\Testing;

use Closure;
use Hypervel\Inertia\Support\Header;
use Hypervel\Support\Arr;
use Hypervel\Support\Json;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Assert as PHPUnit;
use PHPUnit\Framework\AssertionFailedError;

use function array_is_list;
use function array_merge;
use function array_values;
use function func_num_args;
use function implode;
use function is_array;
use function is_null;
use function is_string;
use function sprintf;
use function str_contains;
use function trim;

class AssertableInertia extends AssertableJson
{
    /**
     * The Inertia component name for this page.
     */
    private string $component;

    /**
     * The current page URL.
     */
    private string $url;

    /**
     * The current asset version.
     */
    private string $version;

    /**
     * Whether history state should be encrypted.
     */
    private bool $encryptHistory;

    /**
     * Whether history should be cleared.
     */
    private bool $clearHistory;

    /**
     * The deferred props (if any).
     *
     * @var array<string, array<int, string>>
     */
    private array $deferredProps;

    /**
     * The Flash Data (if any).
     *
     * @var array<array-key, mixed>
     */
    private array $flash;

    /**
     * Create an AssertableInertia instance from a test response.
     *
     * @param TestResponse<*> $response
     */
    public static function fromTestResponse(TestResponse $response): self
    {
        try {
            if ($response->headers->has(Header::INERTIA)) {
                $page = $response->json();
            } else {
                $page = Json::decode(Json::encode($response->viewData('page')));
            }

            PHPUnit::assertIsArray($page);
            PHPUnit::assertArrayHasKey('component', $page);
            PHPUnit::assertArrayHasKey('props', $page);
            PHPUnit::assertArrayHasKey('url', $page);
            PHPUnit::assertArrayHasKey('version', $page);
        } catch (AssertionFailedError $e) {
            PHPUnit::fail('Not a valid Inertia response.');
        }

        if (($page['preserveBigIntegers'] ?? false) === true) {
            $page['props'] = static::decodeBigIntegers($page['props']);
            $page['flash'] = static::decodeBigIntegers($page['flash'] ?? []);
        }

        $instance = static::fromArray($page['props']);
        $instance->component = $page['component'];
        $instance->url = $page['url'];
        $instance->version = $page['version'];
        $instance->encryptHistory = isset($page['encryptHistory']);
        $instance->clearHistory = isset($page['clearHistory']);
        $instance->deferredProps = $page['deferredProps'] ?? [];
        $instance->flash = $page['flash'] ?? [];

        return $instance;
    }

    /**
     * Turn big integer markers back into integers, so assertions are made
     * against the values that were passed to the response.
     *
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    protected static function decodeBigIntegers(array $value): array
    {
        foreach ($value as $key => $nested) {
            if (! is_array($nested)) {
                continue;
            }

            $value[$key] = is_string($nested['$bigint'] ?? null)
                ? (int) $nested['$bigint']
                : static::decodeBigIntegers($nested);
        }

        return $value;
    }

    /**
     * Assert that the page uses the given component.
     */
    public function component(string $value, ?bool $shouldExist = null): self
    {
        PHPUnit::assertSame($value, $this->component, 'Unexpected Inertia page component.');

        if ($shouldExist || (is_null($shouldExist) && config()->boolean('inertia.testing.ensure_pages_exist', true))) {
            try {
                app('inertia.view-finder')->find($this->component);
            } catch (InvalidArgumentException $exception) {
                PHPUnit::fail(sprintf('Inertia page component file [%s] does not exist.', $value));
            }
        }

        return $this;
    }

    /**
     * Assert that the current page URL matches the expected value.
     */
    public function url(string $value): self
    {
        PHPUnit::assertSame($value, $this->url, 'Unexpected Inertia page url.');

        return $this;
    }

    /**
     * Assert that the current asset version matches the expected value.
     */
    public function version(string $value): self
    {
        PHPUnit::assertSame($value, $this->version, 'Unexpected Inertia asset version.');

        return $this;
    }

    /**
     * @param null|list<string> $groups
     */
    public function loadDeferredProps(?array $groups = null, ?Closure $callback = null): self
    {
        PHPUnit::assertNotEmpty($this->deferredProps, 'This page has no deferred props.');

        if ($groups === null) {
            $selected = $this->deferredProps;
        } else {
            $this->validateSelection($groups);
            $selected = [];

            foreach ($groups as $group) {
                PHPUnit::assertArrayHasKey($group, $this->deferredProps, "Unknown deferred group [{$group}].");
                $selected[] = $this->deferredProps[$group];
            }
        }

        return $this->reloadOnly(array_merge(...array_values($selected)), $callback);
    }

    /**
     * @param null|list<string> $only
     * @param null|list<string> $except
     */
    public function reload(?Closure $callback = null, ?array $only = null, ?array $except = null): self
    {
        if ($only !== null) {
            $this->validateSelection($only);
        }

        if ($except !== null) {
            $this->validateSelection($except);
        }

        $reloadRequest = new ReloadRequest(
            $this->url,
            $this->component,
            $this->version,
            $only === null ? null : implode(',', $only),
            $except === null ? null : implode(',', $except),
        );

        $assertable = self::fromTestResponse($reloadRequest());
        $assertable->component($this->component);
        $assertable->url($this->url);
        $assertable->version($this->version);

        if ($callback !== null) {
            $callback($assertable);
        }

        return $this;
    }

    /**
     * @param list<string> $only
     */
    public function reloadOnly(array $only, ?Closure $callback = null): self
    {
        return $this->reload(only: $only, callback: function (self $page) use ($only, $callback) {
            foreach ($only as $name) {
                $page->has($name);
            }

            $callback?->__invoke($page);
        });
    }

    /**
     * @param list<string> $except
     */
    public function reloadExcept(array $except, ?Closure $callback = null): self
    {
        return $this->reload(except: $except, callback: function (self $page) use ($except, $callback) {
            foreach ($except as $name) {
                $page->missing($name);
            }

            $callback?->__invoke($page);
        });
    }

    /**
     * @param array<array-key, mixed> $names
     */
    private function validateSelection(array $names): void
    {
        if ($names === [] || ! array_is_list($names)) {
            PHPUnit::fail('Pass a nonempty list of names for the selection.');
        }

        foreach ($names as $name) {
            if (! is_string($name) || trim($name) === '' || str_contains($name, ',')) {
                PHPUnit::fail('Each selection must be a nonblank string without commas.');
            }
        }
    }

    /**
     * Assert that the Flash Data contains the given key, optionally with the expected value.
     */
    public function hasFlash(string $key, mixed $expected = null): self
    {
        func_num_args() > 1
            ? static::assertFlashHas($this->flash, $key, $expected)
            : static::assertFlashHas($this->flash, $key);

        return $this;
    }

    /**
     * Assert that the Flash Data does not contain the given key.
     */
    public function missingFlash(string $key): self
    {
        static::assertFlashMissing($this->flash, $key);

        return $this;
    }

    /**
     * Assert that the given flash data array contains the given key, optionally with the expected value.
     *
     * @param array<array-key, mixed> $flash
     */
    public static function assertFlashHas(array $flash, string $key, mixed $expected = null): void
    {
        PHPUnit::assertTrue(
            Arr::has($flash, $key),
            sprintf('Inertia Flash Data is missing key [%s].', $key)
        );

        if (func_num_args() > 2) {
            PHPUnit::assertSame(
                $expected,
                Arr::get($flash, $key),
                sprintf('Inertia Flash Data [%s] does not match expected value.', $key)
            );
        }
    }

    /**
     * Assert that the given flash data array does not contain the given key.
     *
     * @param array<array-key, mixed> $flash
     */
    public static function assertFlashMissing(array $flash, string $key): void
    {
        PHPUnit::assertFalse(
            Arr::has($flash, $key),
            sprintf('Inertia Flash Data has unexpected key [%s].', $key)
        );
    }

    /**
     * Convert the instance to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge(
            [
                'component' => $this->component,
                'props' => $this->prop(),
                'url' => $this->url,
                'version' => $this->version,
                'flash' => $this->flash,
            ],
            $this->encryptHistory ? ['encryptHistory' => true] : [],
            $this->clearHistory ? ['clearHistory' => true] : [],
        );
    }
}
