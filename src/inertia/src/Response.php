<?php

declare(strict_types=1);

namespace Hypervel\Inertia;

use BackedEnum;
use Closure;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Inertia\DevTools\DevTools;
use Hypervel\Inertia\Support\Header;
use Hypervel\Inertia\Support\RequestAttribute;
use Hypervel\Inertia\Support\SessionKey;
use Hypervel\Support\Facades\App;
use Hypervel\Support\Facades\Response as ResponseFactory;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use UnitEnum;

use function array_merge;
use function array_replace;
use function is_array;
use function str_contains;
use function str_ends_with;

class Response implements Responsable
{
    use Macroable;
    use PreservesBigIntegers;

    /**
     * The name of the root component.
     */
    protected string $component;

    /**
     * The page props.
     *
     * @var array<array-key, mixed|ProvidesInertiaProperties>
     */
    protected array $props;

    /**
     * The name of the root view.
     */
    protected string $rootView;

    /**
     * The asset version.
     */
    protected string $version;

    /**
     * Indicates if the browser history should be cleared.
     */
    protected bool $clearHistory;

    /**
     * Indicates if the URL fragment should be preserved across redirects.
     */
    protected bool $preserveFragment;

    /**
     * Indicates if the browser history should be encrypted.
     */
    protected bool $encryptHistory;

    /**
     * The view data.
     *
     * @var array<string, mixed>
     */
    protected array $viewData = [];

    /**
     * The URL resolver callback.
     */
    protected ?Closure $urlResolver = null;

    /**
     * The shared properties (before merge with page props).
     *
     * @var array<array-key, mixed|ProvidesInertiaProperties>
     */
    protected array $sharedProps = [];

    /**
     * Create a new Inertia response instance.
     *
     * @param array<array-key, mixed|ProvidesInertiaProperties> $sharedProps
     * @param array<array-key, mixed|ProvidesInertiaProperties> $props
     */
    public function __construct(
        string $component,
        array $sharedProps,
        array $props,
        string $rootView = 'app',
        string $version = '',
        bool $encryptHistory = false,
        ?Closure $urlResolver = null,
        bool $preserveBigIntegers = false,
    ) {
        $this->component = $component;
        $this->sharedProps = $sharedProps;
        $this->props = $props;
        $this->rootView = $rootView;
        $this->version = $version;
        $this->clearHistory = session()->pull(SessionKey::CLEAR_HISTORY, false);
        $this->preserveFragment = session()->pull(SessionKey::PRESERVE_FRAGMENT, false);
        $this->encryptHistory = $encryptHistory;
        $this->urlResolver = $urlResolver;
        $this->preserveBigIntegers = $preserveBigIntegers;
    }

    /**
     * Preserve integers outside JavaScript's safe range as BigInt values.
     *
     * @return $this
     */
    public function preserveBigIntegers(bool $preserve = true): self
    {
        $this->preserveBigIntegers = $preserve;

        return $this;
    }

    /**
     * Add additional properties to the page.
     *
     * @param array<array-key, mixed>|int|ProvidesInertiaProperties|string $key
     * @return $this
     */
    public function with(array|ProvidesInertiaProperties|int|string $key, mixed $value = null): self
    {
        if ($key instanceof ProvidesInertiaProperties) {
            $this->props[] = $key;
        } elseif (is_array($key)) {
            $this->props = array_merge($this->props, $key);
        } else {
            $this->props[$key] = $value;
        }

        return $this;
    }

    /**
     * Add additional data to the view.
     *
     * @param array<string, mixed>|string $key
     * @return $this
     */
    public function withViewData(array|string $key, mixed $value = null): self
    {
        if (is_array($key)) {
            $this->viewData = array_merge($this->viewData, $key);
        } else {
            $this->viewData[$key] = $value;
        }

        return $this;
    }

    /**
     * Set the root view.
     *
     * @return $this
     */
    public function rootView(string $rootView): self
    {
        $this->rootView = $rootView;

        return $this;
    }

    /**
     * Add flash data to the response.
     *
     * @param array<array-key, mixed>|BackedEnum|string|UnitEnum $key
     * @return $this
     */
    public function flash(BackedEnum|UnitEnum|string|array $key, mixed $value = null): self
    {
        Inertia::flash($key, $value);

        return $this;
    }

    /**
     * Create an HTTP response that represents the object.
     */
    public function toResponse(Request $request): SymfonyResponse
    {
        $resolver = new PropsResolver($request, $this->component);
        [$resolvedProps, $resolvedMetadata] = $resolver->resolve($this->sharedProps, $this->props);

        $resolvedProps = $this->encodeBigIntegersWhenEnabled($resolvedProps);

        $page = array_merge(
            [
                'component' => $this->component,
                'props' => $resolvedProps,
                'url' => $this->getUrl($request),
                'version' => $this->version,
            ],
            $resolvedMetadata,
            $this->resolvePreserveBigIntegers($request),
            $this->resolveClearHistory($request),
            $this->resolveEncryptHistory($request),
            $this->resolveFlashData($request),
            $this->resolvePreserveFragment($request),
        );

        if ($request->header(Header::INERTIA)) {
            $response = new JsonResponse($page, 200, [Header::INERTIA => 'true']);
        } else {
            InertiaState::current()->setPage($page);

            // @phpstan-ignore argument.type (the application chooses the view at runtime)
            $response = ResponseFactory::view($this->rootView, ['page' => $page] + $this->viewData);
        }

        // Recorded once the response exists, so a page whose root view or JSON encoding fails
        // is not recorded as the error response that replaces it.
        DevTools::recorder($request)?->pageRendered($request, $page, $resolvedProps);

        return $response;
    }

    /**
     * Resolve the clear history flag.
     *
     * @return array<string, mixed>
     */
    protected function resolveClearHistory(Request $request): array
    {
        return $this->clearHistory ? ['clearHistory' => true] : [];
    }

    /**
     * Resolve the encrypt history flag.
     *
     * @return array<string, mixed>
     */
    protected function resolveEncryptHistory(Request $request): array
    {
        return $this->encryptHistory ? ['encryptHistory' => true] : [];
    }

    /**
     * Resolve flash data from the session.
     *
     * @return array<string, mixed>
     */
    protected function resolveFlashData(Request $request): array
    {
        $flash = Inertia::pullFlashed($request);

        if (! $flash) {
            return [];
        }

        // Keep track of the pulled flash data so the middleware may put it back in the
        // session when this page is replaced by a full page reload on a version change.
        $request->attributes->set(RequestAttribute::PULLED_FLASH_DATA, array_replace(
            $request->attributes->get(RequestAttribute::PULLED_FLASH_DATA, []),
            $flash,
        ));

        return ['flash' => $this->encodeBigIntegersWhenEnabled($flash)];
    }

    /**
     * Resolve the preserve big integers flag.
     *
     * @return array<string, mixed>
     */
    protected function resolvePreserveBigIntegers(Request $request): array
    {
        return $this->preserveBigIntegers ? ['preserveBigIntegers' => true] : [];
    }

    /**
     * Resolve the preserve fragment flag from the session.
     *
     * @return array<string, mixed>
     */
    protected function resolvePreserveFragment(Request $request): array
    {
        return $this->preserveFragment ? ['preserveFragment' => true] : [];
    }

    /**
     * Get the URL from the request while preserving the trailing slash.
     */
    protected function getUrl(Request $request): string
    {
        if ($this->urlResolver !== null) {
            return App::call($this->urlResolver, ['request' => $request]);
        }

        $url = Str::start(Str::after($request->fullUrl(), $request->getSchemeAndHttpHost()), '/');
        $rawUri = Str::before($request->getRequestUri(), '?');

        return str_ends_with($rawUri, '/') ? $this->finishUrlWithTrailingSlash($url) : $url;
    }

    /**
     * Ensure the URL has a trailing slash before the query string.
     */
    protected function finishUrlWithTrailingSlash(string $url): string
    {
        // Make sure the relative URL ends with a trailing slash and re-append the query string if it exists.
        $urlWithoutQueryWithTrailingSlash = Str::finish(Str::before($url, '?'), '/');

        return str_contains($url, '?')
            ? $urlWithoutQueryWithTrailingSlash . '?' . Str::after($url, '?')
            : $urlWithoutQueryWithTrailingSlash;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
        static::$plainJsonClasses = [];
    }
}
