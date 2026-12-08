<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Translation;

use Countable;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;

interface Translator
{
    /**
     * Determine if a translation exists for a given locale.
     */
    public function hasForLocale(string $key, ?string $locale = null): bool;

    /**
     * Determine if a translation exists.
     */
    public function has(string $key, ?string $locale = null, bool $fallback = true): bool;

    /**
     * Get the translation for a given key.
     *
     * @param array<array-key, mixed> $replace
     * @return array<array-key, mixed>|string
     */
    public function get(string $key, array $replace = [], ?string $locale = null, bool $fallback = true): array|string;

    /**
     * Get the specified string translation value.
     *
     * @param array<array-key, mixed> $replace
     *
     * @throws InvalidArgumentException
     */
    public function string(string $key, array $replace = [], ?string $locale = null, bool $fallback = true): string;

    /**
     * Get the specified array translation value.
     *
     * @param array<array-key, mixed> $replace
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function array(string $key, array $replace = [], ?string $locale = null, bool $fallback = true): array;

    /**
     * Get a translation according to an integer value.
     *
     * @param array<array-key, mixed>|Countable|float|int $number
     * @param array<array-key, mixed> $replace
     */
    public function choice(string $key, array|Countable|float|int $number, array $replace = [], ?string $locale = null): string;

    /**
     * Get the current locale being used.
     */
    public function locale(): string;

    /**
     * Get the current locale being used.
     */
    public function getLocale(): string;

    /**
     * Set the current locale.
     */
    public function setLocale(string $locale): void;

    /**
     * Get the fallback locale being used.
     */
    public function getFallback(): string;

    /**
     * Set the fallback locale being used.
     *
     * The fallback is shared by the worker's Translator instance and affects
     * every subsequent translation lookup in that worker. Use setLocale() for a
     * current-request locale override.
     */
    #[BootOnly(whenShared: true)]
    public function setFallback(string $fallback): void;
}
