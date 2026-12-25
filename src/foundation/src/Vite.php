<?php

declare(strict_types=1);

namespace Hypervel\Foundation;

use Exception;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Js;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use JsonException;
use RuntimeException;

use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_unique;
use function file_exists;
use function implode;
use function in_array;
use function is_array;
use function is_callable;
use function is_file;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function trim;

class Vite implements Htmlable
{
    use Macroable;

    /**
     * The Content Security Policy nonce context key.
     */
    protected const string NONCE_CONTEXT_KEY = '__foundation.vite.nonce';

    /**
     * The entry points context key.
     */
    protected const string ENTRY_POINTS_CONTEXT_KEY = '__foundation.vite.entry_points';

    /**
     * The preloaded assets context key.
     */
    protected const string PRELOADED_ASSETS_CONTEXT_KEY = '__foundation.vite.preloaded_assets';

    /**
     * The key to check for integrity hashes within the manifest.
     */
    protected string|false $integrityKey = 'integrity';

    /**
     * The path to the "hot" file.
     */
    protected ?string $hotFile = null;

    /**
     * The path to the build directory.
     */
    protected string $buildDirectory = 'build';

    /**
     * The name of the manifest file.
     */
    protected string $manifestFilename = 'manifest.json';

    /**
     * The custom asset path resolver.
     *
     * @var null|(callable(string, ?bool): string)
     */
    protected $assetPathResolver;

    /**
     * The script tag attributes resolvers.
     *
     * @var array<int, callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>>
     */
    protected array $scriptTagAttributesResolvers = [];

    /**
     * The style tag attributes resolvers.
     *
     * @var array<int, callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>>
     */
    protected array $styleTagAttributesResolvers = [];

    /**
     * The preload tag attributes resolvers.
     *
     * @var array<int, callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): (array<array-key, mixed>|false)>
     */
    protected array $preloadTagAttributesResolvers = [];

    /**
     * The cached manifest files.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    protected static array $manifests = [];

    /**
     * The ViteFonts instance.
     */
    protected ?ViteFonts $fonts = null;

    /**
     * The name of the font manifest file.
     */
    protected string $fontsManifestFilename = 'fonts-manifest.json';

    /**
     * The prefetching strategy (waterfall or aggressive) to use.
     */
    protected ?string $prefetchStrategy = null;

    /**
     * The number of assets to load concurrently when using the "waterfall" strategy.
     */
    protected int $prefetchConcurrently = 3;

    /**
     * The name of the event that should trigger prefetching. The event must be dispatched on the `window`.
     */
    protected string $prefetchEvent = 'load';

    /**
     * Get the preloaded assets.
     *
     * @return array<string, list<string>>
     */
    public function preloadedAssets(): array
    {
        return CoroutineContext::get(static::PRELOADED_ASSETS_CONTEXT_KEY, []);
    }

    /**
     * Set the preloaded assets.
     *
     * @param array<string, list<string>> $preloadedAssets
     */
    protected function setPreloadedAssets(array $preloadedAssets): void
    {
        CoroutineContext::set($this::PRELOADED_ASSETS_CONTEXT_KEY, $preloadedAssets);
    }

    /**
     * Get the Content Security Policy nonce applied to all generated tags.
     */
    public function cspNonce(): ?string
    {
        return CoroutineContext::get(static::NONCE_CONTEXT_KEY);
    }

    /**
     * Generate or set a Content Security Policy nonce to apply to all generated tags.
     */
    public function useCspNonce(?string $nonce = null): string
    {
        $nonce = $nonce ?? Str::random(40);
        CoroutineContext::set(static::NONCE_CONTEXT_KEY, $nonce);

        return $nonce;
    }

    /**
     * Use the given key to detect integrity hashes in the manifest.
     *
     * The key is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useIntegrityKey(string|false $key): static
    {
        $this->integrityKey = $key;

        return $this;
    }

    /**
     * Set the Vite entry points.
     *
     * @param array<int, string> $entryPoints
     * @return $this
     */
    public function withEntryPoints(array $entryPoints): static
    {
        CoroutineContext::set(static::ENTRY_POINTS_CONTEXT_KEY, $entryPoints);

        return $this;
    }

    /**
     * Merge additional Vite entry points with the current set.
     *
     * @param array<int, string> $entryPoints
     * @return $this
     */
    public function mergeEntryPoints(array $entryPoints): static
    {
        $currentEntryPoints = CoroutineContext::get(static::ENTRY_POINTS_CONTEXT_KEY, []);

        return $this->withEntryPoints(array_unique([
            ...$currentEntryPoints,
            ...$entryPoints,
        ]));
    }

    /**
     * Set the filename for the manifest file.
     *
     * The filename is stored on the shared Vite instance and affects every
     * subsequent manifest lookup by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useManifestFilename(string $filename): static
    {
        $this->manifestFilename = $filename;

        return $this;
    }

    /**
     * Resolve asset paths using the provided resolver.
     *
     * The resolver is stored on the shared Vite instance and affects every
     * subsequent asset path generated by this worker.
     *
     * @param null|(callable(string, ?bool): string) $resolver
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function createAssetPathsUsing(?callable $resolver): static
    {
        // @phpstan-ignore assign.propertyType (@TODO: Remove once PHPStan preserves nullable parameters in nullable closures.)
        $this->assetPathResolver = $resolver;

        return $this;
    }

    /**
     * Get the Vite "hot" file path.
     */
    public function hotFile(): string
    {
        return $this->hotFile ?? public_path('/hot');
    }

    /**
     * Set the Vite "hot" file path.
     *
     * The path is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useHotFile(string $path): static
    {
        $this->hotFile = $path;

        return $this;
    }

    /**
     * Set the Vite build directory.
     *
     * The directory is stored on the shared Vite instance and affects
     * every subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useBuildDirectory(string $path): static
    {
        $this->buildDirectory = $path;

        return $this;
    }

    /**
     * Use the given callback to resolve attributes for script tags.
     *
     * The resolver persists on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @param array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>) $attributes
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useScriptTagAttributes(callable|array $attributes): static
    {
        if (! is_callable($attributes)) {
            $attributes = fn () => $attributes;
        }

        $this->scriptTagAttributesResolvers[] = $attributes;

        return $this;
    }

    /**
     * Use the given callback to resolve attributes for style tags.
     *
     * The resolver persists on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @param array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>) $attributes
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useStyleTagAttributes(callable|array $attributes): static
    {
        if (! is_callable($attributes)) {
            $attributes = fn () => $attributes;
        }

        $this->styleTagAttributesResolvers[] = $attributes;

        return $this;
    }

    /**
     * Use the given callback to resolve attributes for preload tags.
     *
     * The resolver persists on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @param array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): (array<array-key, mixed>|false))|false $attributes
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function usePreloadTagAttributes(callable|array|false $attributes): static
    {
        if (! is_callable($attributes)) {
            $attributes = fn () => $attributes;
        }

        $this->preloadTagAttributesResolvers[] = $attributes;

        return $this;
    }

    /**
     * Eagerly prefetch assets.
     *
     * The strategy is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function prefetch(?int $concurrency = null, string $event = 'load'): static
    {
        $this->prefetchEvent = $event;

        return $concurrency === null
            ? $this->usePrefetchStrategy('aggressive')
            : $this->usePrefetchStrategy('waterfall', ['concurrency' => $concurrency]);
    }

    /**
     * Use the "waterfall" prefetching strategy.
     *
     * The strategy is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useWaterfallPrefetching(?int $concurrency = null): static
    {
        return $this->usePrefetchStrategy('waterfall', [
            'concurrency' => $concurrency ?? $this->prefetchConcurrently,
        ]);
    }

    /**
     * Use the "aggressive" prefetching strategy.
     *
     * The strategy is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useAggressivePrefetching(): static
    {
        return $this->usePrefetchStrategy('aggressive');
    }

    /**
     * Set the prefetching strategy.
     *
     * The strategy is stored on the shared Vite instance and affects every
     * subsequent asset render by this worker.
     *
     * @param array<string, mixed> $config
     * @return $this
     *
     * @throws Exception
     */
    #[BootOnly(whenShared: true)]
    public function usePrefetchStrategy(?string $strategy, array $config = []): static
    {
        $this->prefetchStrategy = $strategy;

        if ($strategy === 'waterfall') {
            $this->prefetchConcurrently = $config['concurrency'] ?? $this->prefetchConcurrently;
        }

        return $this;
    }

    /**
     * Generate Vite tags for an entrypoint.
     *
     * @param array<int, string>|string $entrypoints
     */
    public function __invoke(string|array $entrypoints, ?string $buildDirectory = null): HtmlString
    {
        $entrypoints = new Collection($entrypoints);
        $buildDirectory ??= $this->buildDirectory;

        if ($this->isRunningHot()) {
            return new HtmlString(
                $entrypoints
                    ->prepend('@vite/client')
                    ->map(fn ($entrypoint) => $this->makeTagForChunk($entrypoint, $this->hotAsset($entrypoint), null, null))
                    ->join('')
            );
        }

        $manifest = $this->manifest($buildDirectory);

        $tags = new Collection;
        $preloads = new Collection;

        foreach ($entrypoints as $entrypoint) {
            $chunk = $this->chunk($manifest, $entrypoint);

            $preloads->push([
                $chunk['src'],
                $this->assetPath("{$buildDirectory}/{$chunk['file']}"),
                $chunk,
                $manifest,
            ]);

            foreach ($this->resolveImports($manifest, $chunk) as $import) {
                $preloads->push([
                    $import,
                    $this->assetPath("{$buildDirectory}/{$manifest[$import]['file']}"),
                    $manifest[$import],
                    $manifest,
                ]);

                foreach ($manifest[$import]['css'] ?? [] as $css) {
                    $partialManifest = (new Collection($manifest))->where('file', $css);

                    $preloads->push([
                        $partialManifest->keys()->first(),
                        $this->assetPath("{$buildDirectory}/{$css}"),
                        $partialManifest->first(),
                        $manifest,
                    ]);

                    $tags->push($this->makeTagForChunk(
                        $partialManifest->keys()->first(),
                        $this->assetPath("{$buildDirectory}/{$css}"),
                        $partialManifest->first(),
                        $manifest
                    ));
                }
            }

            $tags->push($this->makeTagForChunk(
                $entrypoint,
                $this->assetPath("{$buildDirectory}/{$chunk['file']}"),
                $chunk,
                $manifest
            ));

            foreach ($chunk['css'] ?? [] as $css) {
                $partialManifest = (new Collection($manifest))->where('file', $css);

                $preloads->push([
                    $partialManifest->keys()->first(),
                    $this->assetPath("{$buildDirectory}/{$css}"),
                    $partialManifest->first(),
                    $manifest,
                ]);

                $tags->push($this->makeTagForChunk(
                    $partialManifest->keys()->first(),
                    $this->assetPath("{$buildDirectory}/{$css}"),
                    $partialManifest->first(),
                    $manifest
                ));
            }
        }

        [$stylesheets, $scripts] = $tags->unique()->partition(fn ($tag) => str_starts_with($tag, '<link'));

        $preloads = $preloads->unique()
            ->sortByDesc(fn ($args) => $this->isCssPath($args[1]))
            ->map(fn ($args) => $this->makePreloadTagForChunk(...$args));

        $base = $preloads->join('') . $stylesheets->join('') . $scripts->join('');

        // Laravel also rechecks isRunningHot() here; that branch already returned above.
        if ($this->prefetchStrategy === null) {
            return new HtmlString($base);
        }

        $discoveredImports = [];

        return (new Collection($entrypoints))
            ->flatMap(fn ($entrypoint) => (new Collection($manifest[$entrypoint]['dynamicImports'] ?? []))
                ->map(fn ($import) => $manifest[$import])
                ->filter(fn ($chunk) => str_ends_with($chunk['file'], '.js') || str_ends_with($chunk['file'], '.css'))
                ->flatMap($f = function (array $chunk) use (&$f, $manifest, &$discoveredImports): Collection {
                    return (new Collection([...$chunk['imports'] ?? [], ...$chunk['dynamicImports'] ?? []]))
                        ->reject(function ($import) use (&$discoveredImports) {
                            if (isset($discoveredImports[$import])) {
                                return true;
                            }

                            $discoveredImports[$import] = true;

                            return false;
                        })
                        ->reduce(
                            fn ($chunks, $import) => $chunks->merge(
                                $f($manifest[$import])
                            ),
                            new Collection([$chunk])
                        )
                        ->merge((new Collection($chunk['css'] ?? []))->map(
                            fn ($css) => (new Collection($manifest))->first(fn ($chunk) => $chunk['file'] === $css) ?? [
                                'file' => $css,
                            ],
                        ));
                })
                ->map(function ($chunk) use ($buildDirectory, $manifest) {
                    $attributes = $this->resolvePreloadTagAttributes(
                        $chunk['src'] ?? null,
                        $url = $this->assetPath("{$buildDirectory}/{$chunk['file']}"),
                        $chunk,
                        $manifest,
                    );
                    if ($attributes === false) {
                        return null;
                    }

                    return (new Collection([
                        ...$attributes,
                        'rel' => 'prefetch',
                        'fetchpriority' => 'low',
                        'href' => $url,
                    ]))->reject(
                        fn ($value) => in_array($value, [null, false], true)
                    )->mapWithKeys(fn ($value, $key) => [
                        $key = (is_int($key) ? $value : $key) => $value === true ? $key : $value,
                    ])->all();
                })
                ->reject(function ($attributes) {
                    return $attributes === null || isset($this->preloadedAssets()[$attributes['href']]);
                }))
            ->unique('href')
            ->values()
            ->pipe(fn ($assets) => with(Js::from($assets), fn ($assets) => match ($this->prefetchStrategy) {
                'waterfall' => new HtmlString($base . <<<HTML

                    <script{$this->nonceAttribute()}>
                         window.addEventListener('{$this->prefetchEvent}', () => window.setTimeout(() => {
                            const makeLink = (asset) => {
                                const link = document.createElement('link')

                                Object.keys(asset).forEach((attribute) => {
                                    link.setAttribute(attribute, asset[attribute])
                                })

                                return link
                            }

                            const loadNext = (assets, count) => window.setTimeout(() => {
                                if (count > assets.length) {
                                    count = assets.length

                                    if (count === 0) {
                                        return
                                    }
                                }

                                const fragment = new DocumentFragment

                                while (count > 0) {
                                    const link = makeLink(assets.shift())
                                    fragment.append(link)
                                    count--

                                    if (assets.length) {
                                        link.onload = () => loadNext(assets, 1)
                                        link.onerror = () => loadNext(assets, 1)
                                    }
                                }

                                document.head.append(fragment)
                            })

                            loadNext({$assets}, {$this->prefetchConcurrently})
                        }))
                    </script>
                    HTML),
                'aggressive' => new HtmlString($base . <<<HTML

                    <script{$this->nonceAttribute()}>
                         window.addEventListener('{$this->prefetchEvent}', () => window.setTimeout(() => {
                            const makeLink = (asset) => {
                                const link = document.createElement('link')

                                Object.keys(asset).forEach((attribute) => {
                                    link.setAttribute(attribute, asset[attribute])
                                })

                                return link
                            }

                            const fragment = new DocumentFragment;
                            {$assets}.forEach((asset) => fragment.append(makeLink(asset)))
                            document.head.append(fragment)
                         }))
                    </script>
                    HTML),
                default => throw new RuntimeException('Unknown prefetch strategy: ' . $this->prefetchStrategy),
            }));
    }

    /**
     * Make tag for the given chunk.
     *
     * @param null|array<string, mixed> $chunk
     * @param null|array<string, array<string, mixed>> $manifest
     */
    protected function makeTagForChunk(?string $src, string $url, ?array $chunk, ?array $manifest): string
    {
        if (
            $this->cspNonce() === null
            && $this->integrityKey !== false
            && ! array_key_exists($this->integrityKey, $chunk ?? [])
            && $this->scriptTagAttributesResolvers === []
            && $this->styleTagAttributesResolvers === []) {
            return $this->isCssPath($url)
                ? $this->makeStylesheetTagWithAttributes($url, [])
                : $this->makeScriptTagWithAttributes($url, []);
        }

        if ($this->isCssPath($url)) {
            return $this->makeStylesheetTagWithAttributes(
                $url,
                $this->resolveStylesheetTagAttributes($src, $url, $chunk, $manifest)
            );
        }

        return $this->makeScriptTagWithAttributes(
            $url,
            $this->resolveScriptTagAttributes($src, $url, $chunk, $manifest)
        );
    }

    /**
     * Make a preload tag for the given chunk.
     *
     * @param null|array<string, mixed> $chunk
     * @param array<string, array<string, mixed>> $manifest
     */
    protected function makePreloadTagForChunk(?string $src, string $url, ?array $chunk, array $manifest): string
    {
        $attributes = $this->resolvePreloadTagAttributes($src, $url, $chunk, $manifest);

        if ($attributes === false) {
            return '';
        }

        $preloadedAssets = $this->preloadedAssets();
        $preloadedAssets[$url] = $this->parseAttributes(
            (new Collection($attributes))->forget('href')->all()
        );
        $this->setPreloadedAssets($preloadedAssets);

        return '<link ' . implode(' ', $this->parseAttributes($attributes)) . ' />';
    }

    /**
     * Resolve the attributes for the chunks generated script tag.
     *
     * @param null|array<string, mixed> $chunk
     * @param null|array<string, array<string, mixed>> $manifest
     * @return array<array-key, mixed>
     */
    protected function resolveScriptTagAttributes(?string $src, string $url, ?array $chunk, ?array $manifest): array
    {
        $attributes = $this->integrityKey !== false
            ? ['integrity' => $chunk[$this->integrityKey] ?? false]
            : [];

        foreach ($this->scriptTagAttributesResolvers as $resolver) {
            $attributes = array_merge($attributes, $resolver($src, $url, $chunk, $manifest));
        }

        return $attributes;
    }

    /**
     * Resolve the attributes for the chunks generated stylesheet tag.
     *
     * @param null|array<string, mixed> $chunk
     * @param null|array<string, array<string, mixed>> $manifest
     * @return array<array-key, mixed>
     */
    protected function resolveStylesheetTagAttributes(?string $src, string $url, ?array $chunk, ?array $manifest): array
    {
        $attributes = $this->integrityKey !== false
            ? ['integrity' => $chunk[$this->integrityKey] ?? false]
            : [];

        foreach ($this->styleTagAttributesResolvers as $resolver) {
            $attributes = array_merge($attributes, $resolver($src, $url, $chunk, $manifest));
        }

        return $attributes;
    }

    /**
     * Resolve the attributes for the chunks generated preload tag.
     *
     * @param null|array<string, mixed> $chunk
     * @param array<string, array<string, mixed>> $manifest
     * @return array<array-key, mixed>|false
     */
    protected function resolvePreloadTagAttributes(?string $src, string $url, ?array $chunk, array $manifest): array|false
    {
        $attributes = $this->isCssPath($url) ? [
            'rel' => 'preload',
            'as' => 'style',
            'href' => $url,
            'nonce' => $this->cspNonce() ?? false,
            'crossorigin' => $this->resolveStylesheetTagAttributes($src, $url, $chunk, $manifest)['crossorigin'] ?? false,
        ] : [
            'rel' => 'modulepreload',
            'as' => 'script',
            'href' => $url,
            'nonce' => $this->cspNonce() ?? false,
            'crossorigin' => $this->resolveScriptTagAttributes($src, $url, $chunk, $manifest)['crossorigin'] ?? false,
        ];

        $attributes = $this->integrityKey !== false
            ? array_merge($attributes, ['integrity' => $chunk[$this->integrityKey] ?? false])
            : $attributes;

        foreach ($this->preloadTagAttributesResolvers as $resolver) {
            if (false === ($resolvedAttributes = $resolver($src, $url, $chunk, $manifest))) {
                return false;
            }

            $attributes = array_merge($attributes, $resolvedAttributes);
        }

        return $attributes;
    }

    // Laravel's deprecated makeTag(), makeScriptTag() and makeStylesheetTag() are omitted; use the *WithAttributes methods.

    /**
     * Generate a script tag with attributes for the given URL.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function makeScriptTagWithAttributes(string $url, array $attributes): string
    {
        $attributes = $this->parseAttributes(array_merge([
            'type' => 'module',
            'src' => $url,
            'nonce' => $this->cspNonce() ?? false,
        ], $attributes));

        return '<script ' . implode(' ', $attributes) . '></script>';
    }

    /**
     * Generate a link tag with attributes for the given URL.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function makeStylesheetTagWithAttributes(string $url, array $attributes): string
    {
        $attributes = $this->parseAttributes(array_merge([
            'rel' => 'stylesheet',
            'href' => $url,
            'nonce' => $this->cspNonce() ?? false,
        ], $attributes));

        return '<link ' . implode(' ', $attributes) . ' />';
    }

    /**
     * Determine whether the given path is a CSS file.
     */
    protected function isCssPath(string $path): bool
    {
        return preg_match('/\.(css|less|sass|scss|styl|stylus|pcss|postcss)(\?[^\.]*)?$/', $path) === 1;
    }

    /**
     * Parse the attributes into key="value" strings.
     *
     * @param array<array-key, mixed> $attributes
     * @return list<string>
     */
    protected function parseAttributes(array $attributes): array
    {
        return (new Collection($attributes))
            ->reject(fn ($value, $key) => in_array($value, [false, null], true))
            ->flatMap(fn ($value, $key) => $value === true ? [$key] : [$key => $value])
            ->map(fn ($value, $key) => is_int($key) ? $value : $key . '="' . $value . '"')
            ->values()
            ->all();
    }

    /**
     * Generate React refresh runtime script.
     */
    public function reactRefresh(): ?HtmlString
    {
        if (! $this->isRunningHot()) {
            return null;
        }

        $attributes = $this->parseAttributes([
            'nonce' => $this->cspNonce(),
        ]);

        return new HtmlString(
            sprintf(
                <<<'HTML'
                <script type="module" %s>
                    import RefreshRuntime from '%s'
                    RefreshRuntime.injectIntoGlobalHook(window)
                    window.$RefreshReg$ = () => {}
                    window.$RefreshSig$ = () => (type) => type
                    window.__vite_plugin_react_preamble_installed__ = true
                </script>
                HTML,
                implode(' ', $attributes),
                $this->hotAsset('@react-refresh')
            )
        );
    }

    /**
     * Get the path to a given asset when running in HMR mode.
     */
    protected function hotAsset(string $asset): string
    {
        $url = $this->devServerUrl()
            ?? throw new ViteException("Unable to read the Vite hot file at [{$this->hotFile()}].");

        return $url . '/' . $asset;
    }

    /**
     * Get the URL of the running Vite development server.
     */
    public function devServerUrl(): ?string
    {
        if (! $this->isRunningHot()) {
            return null;
        }

        $path = $this->hotFile();
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new ViteException("Unable to read the Vite hot file at [{$path}].");
        }

        return rtrim($contents);
    }

    /**
     * Get the URL for an asset.
     */
    public function asset(string $asset, ?string $buildDirectory = null): string
    {
        $buildDirectory ??= $this->buildDirectory;

        if ($this->isRunningHot()) {
            return $this->hotAsset($asset);
        }

        $chunk = $this->chunk($this->manifest($buildDirectory), $asset);

        return $this->assetPath($buildDirectory . '/' . $chunk['file']);
    }

    /**
     * Get the content of a given asset.
     *
     * @throws ViteException
     */
    public function content(string $asset, ?string $buildDirectory = null): string
    {
        $buildDirectory ??= $this->buildDirectory;

        $chunk = $this->chunk($this->manifest($buildDirectory), $asset);

        $path = $this->publicPath($buildDirectory . '/' . $chunk['file']);

        if (! is_file($path) || ! file_exists($path)) {
            throw new ViteException("Unable to locate file from Vite manifest: {$path}.");
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new ViteException("Unable to read file from Vite manifest: {$path}.");
        }

        return $contents;
    }

    /**
     * Generate an asset path for the application.
     */
    protected function assetPath(string $path, ?bool $secure = null): string
    {
        return ($this->assetPathResolver ?? asset(...))($path, $secure);
    }

    /**
     * Generate a public path for an asset.
     */
    protected function publicPath(string $path): string
    {
        return public_path($path);
    }

    /**
     * Get the manifest file for the given build directory.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws ViteException
     */
    protected function manifest(string $buildDirectory): array
    {
        $path = $this->manifestPath($buildDirectory);

        if (! isset(static::$manifests[$path])) {
            if (! is_file($path)) {
                throw new ViteException("Vite manifest not found at: {$path}");
            }

            $contents = @file_get_contents($path);

            if ($contents === false) {
                throw new ViteException("Unable to read the Vite manifest at [{$path}].");
            }

            try {
                $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new ViteException("Unable to parse the Vite manifest at [{$path}].", previous: $exception);
            }

            if (! is_array($manifest)) {
                throw new ViteException("The Vite manifest at [{$path}] is invalid.");
            }

            static::$manifests[$path] = $manifest;
        }

        return static::$manifests[$path];
    }

    /**
     * Get the path to the manifest file for the given build directory.
     */
    protected function manifestPath(string $buildDirectory): string
    {
        return $this->publicPath($buildDirectory . '/' . $this->manifestFilename);
    }

    /**
     * Get a unique hash representing the current manifest, or null if there is no manifest.
     */
    public function manifestHash(?string $buildDirectory = null): ?string
    {
        $buildDirectory ??= $this->buildDirectory;

        if ($this->isRunningHot()) {
            return null;
        }

        if (! is_file($path = $this->manifestPath($buildDirectory))) {
            return null;
        }

        return @hash_file('xxh128', $path) ?: null;
    }

    /**
     * Recursively resolve all imports for the given chunk.
     *
     * @param array<string, array<string, mixed>> $manifest
     * @param array<string, mixed> $chunk
     * @param array<array-key, bool> $seen
     * @return list<string>
     */
    protected function resolveImports(array $manifest, array $chunk, array $seen = []): array
    {
        return $this->collectImports($manifest, $chunk, $seen);
    }

    /**
     * Recursively collect the imports for the given chunk, visiting each chunk only once.
     *
     * @param array<string, array<string, mixed>> $manifest
     * @param array<string, mixed> $chunk
     * @param array<array-key, bool> $seen
     * @return list<string>
     */
    protected function collectImports(array $manifest, array $chunk, array &$seen): array
    {
        $imports = [];

        foreach ($chunk['imports'] ?? [] as $import) {
            if (isset($seen[$import])) {
                continue;
            }

            $seen[$import] = true;

            $imports[] = $import;

            if (isset($manifest[$import])) {
                $imports = array_merge($imports, $this->collectImports($manifest, $manifest[$import], $seen));
            }
        }

        return $imports;
    }

    /**
     * Get the chunk for the given entry point / asset.
     *
     * @param array<string, array<string, mixed>> $manifest
     * @return array<string, mixed>
     *
     * @throws ViteException
     */
    protected function chunk(array $manifest, string $file): array
    {
        if (! isset($manifest[$file])) {
            throw new ViteException("Unable to locate file in Vite manifest: {$file}.");
        }

        return $manifest[$file];
    }

    /**
     * Get the nonce attribute for the prefetch script tags.
     */
    protected function nonceAttribute(): HtmlString
    {
        if ($this->cspNonce() === null) {
            return new HtmlString('');
        }

        return new HtmlString(' nonce="' . $this->cspNonce() . '"');
    }

    /**
     * Render font preload links and inline styles.
     *
     * @param null|list<string>|string $aliases
     *
     * @throws ViteException
     */
    public function fonts(array|string|null $aliases = null): HtmlString
    {
        $isHot = $this->isRunningHot();

        $fonts = $this->viteFonts();

        $manifest = $fonts->manifest($isHot, $this->buildDirectory, $this->fontsManifestFilename, $this->hotFile());

        if ($manifest === null) {
            return new HtmlString('');
        }

        $fonts->ensureValidManifest($manifest);

        $preloads = $manifest['preloads'] ?? [];

        if ($aliases !== null) {
            $aliases = is_string($aliases)
                ? [$aliases]
                : $aliases;

            $fonts->ensureValidFamilies($aliases, $manifest);

            $preloads = array_filter($preloads, fn ($preload) => in_array($preload['alias'] ?? null, $aliases, true));
        }

        $fonts->ensureValidPreloads($preloads, $isHot);

        $preloadsHtml = $this->renderFontPreloads($preloads);
        $styleHtml = $this->renderFontStyle($manifest, $aliases);

        return new HtmlString(match (true) {
            $preloadsHtml !== '' && $styleHtml !== '' => $preloadsHtml . "\n" . $styleHtml,
            default => $preloadsHtml . $styleHtml,
        });
    }

    /**
     * Render preload link tags for font entries.
     *
     * @param list<array<string, string>> $preloads
     */
    protected function renderFontPreloads(array $preloads): string
    {
        $tags = [];
        $preloadedAssets = $this->preloadedAssets();

        foreach ($preloads as $preload) {
            $url = $preload['url'] ?? $this->assetPath($this->buildDirectory . '/' . $preload['file']);

            if (isset($preloadedAssets[$url])) {
                continue;
            }

            $attributes = $this->resolveFontPreloadAttributes($url, $preload);

            if ($attributes === false) {
                continue;
            }

            $preloadedAssets[$url] = $this->parseAttributes(
                (new Collection($attributes))->forget('href')->all()
            );

            $tags[] = '<link ' . implode(' ', $this->parseAttributes($attributes)) . ' />';
        }

        $this->setPreloadedAssets($preloadedAssets);

        return implode("\n", $tags);
    }

    /**
     * Resolve the attributes for a font preload tag.
     *
     * @param array<string, string> $preload
     * @return array<array-key, mixed>|false
     */
    protected function resolveFontPreloadAttributes(string $url, array $preload): array|false
    {
        $attributes = [
            'rel' => 'preload',
            'as' => $preload['as'] ?? 'font',
            'href' => $url,
            'type' => $preload['type'] ?? false,
            'crossorigin' => $preload['crossorigin'] ?? false,
            'nonce' => $this->cspNonce() ?? false,
        ];

        foreach ($this->preloadTagAttributesResolvers as $resolver) {
            if (false === ($resolved = $resolver('fonts', $url, [], []))) {
                return false;
            }

            $attributes = array_merge($attributes, $resolved);
        }

        return $attributes;
    }

    /**
     * Render the inline style block for the font manifest.
     *
     * @param array<string, mixed> $manifest
     * @param null|list<string> $aliases
     */
    protected function renderFontStyle(array $manifest, ?array $aliases): string
    {
        $css = $this->viteFonts()->resolveStyleContent($manifest, $aliases, $this->buildDirectory);

        if ($css === '') {
            return '';
        }

        $attributes = $this->parseAttributes([
            'nonce' => $this->cspNonce() ?? false,
        ]);

        $attributeString = $attributes ? ' ' . implode(' ', $attributes) : '';

        return "<style{$attributeString}>\n" . trim($css, "\n") . "\n</style>";
    }

    /**
     * Get the ViteFonts instance.
     */
    protected function viteFonts(): ViteFonts
    {
        return $this->fonts ??= new ViteFonts;
    }

    /**
     * Set the font manifest filename.
     *
     * The filename is stored on the shared Vite instance and affects every
     * subsequent font manifest lookup by this worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function useFontsManifestFilename(string $filename): static
    {
        $this->fontsManifestFilename = $filename;

        return $this;
    }

    /**
     * Determine if the HMR server is running.
     */
    public function isRunningHot(): bool
    {
        return is_file($this->hotFile());
    }

    /**
     * Get the Vite tag content as a string of HTML.
     */
    public function toHtml(): string
    {
        $entryPoints = CoroutineContext::get(static::ENTRY_POINTS_CONTEXT_KEY, []);

        return $this->__invoke($entryPoints)->toHtml();
    }

    /**
     * Flush all Vite state.
     *
     * Clears worker-wide Vite manifests and request-local context used by
     * subsequent asset rendering.
     */
    #[BootOrTestsOnly]
    public static function flush(): void
    {
        CoroutineContext::forget(static::NONCE_CONTEXT_KEY);
        CoroutineContext::forget(static::ENTRY_POINTS_CONTEXT_KEY);
        CoroutineContext::forget(static::PRELOADED_ASSETS_CONTEXT_KEY);

        static::$manifests = [];
        ViteFonts::flush();
        static::flushMacros();
    }
}
