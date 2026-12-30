<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\Json;
use Hypervel\Telescope\Telescope;

use function array_key_exists;
use function array_replace;
use function array_shift;
use function explode;
use function implode;
use function is_array;
use function is_string;
use function preg_replace;
use function str_contains;
use function strpos;
use function strstr;
use function strtolower;
use function substr;
use function urldecode;

abstract class Watcher
{
    /**
     * Create a new watcher instance.
     *
     * @param array<string, mixed> $options the configured watcher options
     */
    public function __construct(
        public array $options = []
    ) {
    }

    /**
     * Register the watcher.
     */
    abstract public function register(Application $app): void;

    /**
     * Set the watcher options.
     *
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): static
    {
        $this->options = $options;

        return $this;
    }

    /**
     * @param array<array-key, array<array-key, null|string>|string> $headers
     * @return array<array-key, string>
     */
    protected function headers(array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $values) {
            $name = strtolower((string) $name);
            if (isset(Telescope::$hiddenHeaders[$name])) {
                $result[$name] = Telescope::REDACTED_VALUE;
                continue;
            }

            $value = is_array($values) ? implode(', ', $values) : $values;
            $result[$name] = match ($name) {
                'location', 'referer', 'x-inertia-location', 'x-inertia-redirect' => $this->hideQueryParameters($value),
                default => $value,
            };
        }

        return $result;
    }

    /**
     * @return null|array{data: array<array-key, mixed>, hidden: array<array-key, mixed>}
     */
    protected function facadeContext(): ?array
    {
        if (! ContextRepository::hasInstance()) {
            return null;
        }

        $repository = ContextRepository::getInstance();
        $data = $repository->all();
        $hidden = $repository->allHidden();

        if (! $data && ! $hidden) {
            return null;
        }

        return [
            'data' => $this->hideParameters($data),
            'hidden' => $this->hideParameters($hidden),
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function hideParameters(array $data, bool $request = false): array
    {
        $hidden = Telescope::$hiddenFields;
        if ($request && array_key_exists('code', $data)) {
            $hidden['paths']['code'] = true;
        }

        return $this->maskFields($data, $hidden['names'], $hidden['paths'], Json::MAXIMUM_NESTING_DEPTH - 1) ?? $data;
    }

    /**
     * Return null for unchanged branches. Storage purges fields beyond its depth limit.
     *
     * @param array<array-key, mixed> $data
     * @param array<array-key, true> $names
     * @param array<array-key, array<array-key, mixed>|true> $paths
     * @return null|array<array-key, mixed>
     */
    private function maskFields(array $data, array $names, array $paths, int $depth): ?array
    {
        $changes = [];
        foreach ($data as $key => $value) {
            $path = $paths[$key] ?? null;
            if (isset($names[$key]) || $path === true) {
                $changes[$key] = Telescope::REDACTED_VALUE;
            } elseif (is_array($value) && $depth > 1) {
                $masked = $this->maskFields($value, $names, $path ?? [], $depth - 1);
                if ($masked !== null) {
                    $changes[$key] = $masked;
                }
            } elseif ($key === 'url' && is_string($value)) {
                $url = $this->hideQueryParameters($value);
                if ($url !== $value) {
                    $changes[$key] = $url;
                }
            }
        }

        // Replace keys without writing through references in application data.
        return $changes === [] ? null : array_replace($data, $changes);
    }

    /**
     * Hide query credentials without changing unrelated URL bytes.
     */
    protected function hideQueryParameters(string $uri): string
    {
        if (str_contains($uri, '@')) {
            $uri = preg_replace('~^((?:[a-z][a-z0-9+.-]*:)?//)[^/?#]*@~i', '$1' . Telescope::REDACTED_VALUE . '@', $uri) ?? Telescope::PURGED_VALUE;
        }

        $fragment = '';
        $fragmentStart = strpos($uri, '#');
        if ($fragmentStart !== false) {
            $fragment = substr($uri, $fragmentStart + 1);
            $fragment = '#' . (str_contains($fragment, '=') ? $this->maskParameters($fragment) : $fragment);
            $uri = substr($uri, 0, $fragmentStart);
        }

        $queryStart = strpos($uri, '?');
        if ($queryStart === false) {
            return $uri . $fragment;
        }

        return substr($uri, 0, $queryStart + 1) . $this->maskParameters(substr($uri, $queryStart + 1)) . $fragment;
    }

    private function maskParameters(string $parameters): string
    {
        $parts = explode('&', $parameters);

        // Parsing into an array would collapse repeated keys and rewrite dotted names.
        foreach ($parts as $index => $part) {
            $name = explode('=', $part, 2)[0];
            if ($this->isHiddenField(urldecode($name))) {
                $parts[$index] = $name . '=' . Telescope::REDACTED_VALUE;
            }
        }

        return implode('&', $parts);
    }

    protected function isHiddenField(string $name): bool
    {
        $hidden = Telescope::$hiddenFields;
        if ($name === 'code' || isset($hidden['names'][$name]) || ($hidden['paths'][$name] ?? null) === true) {
            return true;
        }

        if (! str_contains($name, '[')) {
            return false;
        }

        $segments = explode('[', $name);
        $root = array_shift($segments);
        if ($root === 'code') {
            return true;
        }
        $path = $hidden['names'][$root] ?? $hidden['paths'][$root] ?? null;
        foreach ($segments as $segment) {
            if ($path === true) {
                return true;
            }

            $key = strstr($segment, ']', true);
            if ($key === false) {
                return false;
            }

            if (isset($hidden['names'][$key])) {
                return true;
            }

            $path = $key === '' ? null : ($path[$key] ?? null);
        }

        return $path === true;
    }
}
