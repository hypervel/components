<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Foundation\Vite as FoundationVite;

/**
 * @method static string asset(string $asset, string|null $buildDirectory = null)
 * @method static string content(string $asset, string|null $buildDirectory = null)
 * @method static \Hypervel\Foundation\Vite createAssetPathsUsing(null|(callable(string, ?bool): string) $resolver)
 * @method static string|null cspNonce()
 * @method static string|null devServerUrl()
 * @method static void flush()
 * @method static void flushMacros()
 * @method static \Hypervel\Support\HtmlString fonts(null|array<int, string>|string $aliases = null)
 * @method static bool hasMacro(string $name)
 * @method static string hotFile()
 * @method static bool isRunningHot()
 * @method static void macro(string $name, callable|object $macro)
 * @method static string|null manifestHash(string|null $buildDirectory = null)
 * @method static \Hypervel\Foundation\Vite mergeEntryPoints(array<int, string> $entryPoints)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Foundation\Vite prefetch(int|null $concurrency = null, string $event = 'load')
 * @method static array<string, array<int, string>> preloadedAssets()
 * @method static \Hypervel\Support\HtmlString|null reactRefresh()
 * @method static string toHtml()
 * @method static \Hypervel\Foundation\Vite useAggressivePrefetching()
 * @method static \Hypervel\Foundation\Vite useBuildDirectory(string $path)
 * @method static string useCspNonce(string|null $nonce = null)
 * @method static \Hypervel\Foundation\Vite useFontsManifestFilename(string $filename)
 * @method static \Hypervel\Foundation\Vite useHotFile(string $path)
 * @method static \Hypervel\Foundation\Vite useIntegrityKey(string|false $key)
 * @method static \Hypervel\Foundation\Vite useManifestFilename(string $filename)
 * @method static \Hypervel\Foundation\Vite usePrefetchStrategy(string|null $strategy, array<string, mixed> $config = [])
 * @method static \Hypervel\Foundation\Vite usePreloadTagAttributes(array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): (array<array-key, mixed>|false))|false $attributes)
 * @method static \Hypervel\Foundation\Vite useScriptTagAttributes(array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>) $attributes)
 * @method static \Hypervel\Foundation\Vite useStyleTagAttributes(array<array-key, mixed>|(callable(?string, string, ?array<string, mixed>, ?array<string, array<string, mixed>>): array<array-key, mixed>) $attributes)
 * @method static \Hypervel\Foundation\Vite useWaterfallPrefetching(int|null $concurrency = null)
 * @method static \Hypervel\Foundation\Vite withEntryPoints(array<int, string> $entryPoints)
 *
 * @see \Hypervel\Foundation\Vite
 */
class Vite extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return FoundationVite::class;
    }
}
