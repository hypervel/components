<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Foundation\Vite;
use Hypervel\Support\HtmlString;

/** @internal */
final class DisabledVite extends Vite
{
    public function __construct(public readonly Vite $original)
    {
    }

    public function __invoke(string|array $entrypoints, ?string $buildDirectory = null): HtmlString
    {
        return new HtmlString('');
    }

    public function __call(string $method, array $parameters): mixed
    {
        return '';
    }

    public function __toString(): string
    {
        return '';
    }

    public function useIntegrityKey(string|false $key): static
    {
        return $this;
    }

    public function useBuildDirectory(string $path): static
    {
        return $this;
    }

    public function useHotFile(string $path): static
    {
        return $this;
    }

    public function withEntryPoints(array $entryPoints): static
    {
        return $this;
    }

    public function useScriptTagAttributes(array|callable $attributes): static
    {
        return $this;
    }

    public function useStyleTagAttributes(array|callable $attributes): static
    {
        return $this;
    }

    public function usePreloadTagAttributes(array|callable|false $attributes): static
    {
        return $this;
    }

    public function useFontsManifestFilename(string $filename): static
    {
        return $this;
    }

    public function preloadedAssets(): array
    {
        return [];
    }

    public function reactRefresh(): HtmlString
    {
        return new HtmlString('');
    }

    public function content(string $asset, ?string $buildDirectory = null): string
    {
        return '';
    }

    public function asset(string $asset, ?string $buildDirectory = null): string
    {
        return '';
    }

    public function fonts(array|string|null $aliases = null): HtmlString
    {
        return new HtmlString('');
    }
}
