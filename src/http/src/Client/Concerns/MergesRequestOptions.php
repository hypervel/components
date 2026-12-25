<?php

declare(strict_types=1);

namespace Hypervel\Http\Client\Concerns;

use SensitiveParameter;

use function array_is_list;
use function array_values;
use function in_array;
use function is_array;

trait MergesRequestOptions
{
    /**
     * The Guzzle request options whose entries accumulate across option layers.
     *
     * @var list<string>
     */
    protected array $mergeableOptions = [
        'form_params',
        'headers',
        'json',
        'multipart',
        'query',
        'telescope_tags',
    ];

    /**
     * Merge HTTP option layers using the request-option merge rules.
     *
     * @param array<string, mixed> ...$layers
     * @return array<string, mixed>
     */
    protected function mergeOptionLayers(#[SensitiveParameter] array ...$layers): array
    {
        $merged = [];

        foreach ($layers as $layer) {
            foreach ($layer as $key => $value) {
                $current = $merged[$key] ?? null;

                // Parts and tags stay lists when filtering leaves gaps. Other options, such as JSON, need their keys.
                if (in_array($key, ['multipart', 'telescope_tags'], true) && is_array($value)) {
                    $value = array_values($value);
                }

                $merged[$key] = is_array($current) && is_array($value)
                    ? $this->mergeOptionValue($current, $value, in_array($key, $this->mergeableOptions, true))
                    : $value;
            }
        }

        return $merged;
    }

    /**
     * Merge an option value from a later layer over the current value.
     *
     * Maps merge by key, with later values winning. Lists such as header values, auth
     * credentials and redirect protocols are replaced whole, since merging them by index
     * would mix entries from both layers. The lists of a mergeable option, such as
     * multipart parts, accumulate instead.
     */
    protected function mergeOptionValue(#[SensitiveParameter] mixed $current, #[SensitiveParameter] mixed $value, bool $mergeable = false): mixed
    {
        if (! is_array($current) || ! is_array($value)) {
            return $value;
        }

        // An empty array adds no keys to a map such as curl, and an empty payload default, such as post()
        // without data, keeps the earlier payload. An empty list still clears an earlier list such as auth.
        if ($value === [] && ($mergeable || ! array_is_list($current))) {
            return $current;
        }

        if (array_is_list($current) || array_is_list($value)) {
            return $mergeable && array_is_list($current) && array_is_list($value)
                ? [...$current, ...$value]
                : $value;
        }

        $merged = [];

        // A fresh array never writes through references in the caller's data.
        foreach ($current as $key => $item) {
            $merged[$key] = $item;
        }

        foreach ($value as $key => $item) {
            $merged[$key] = $this->mergeOptionValue($merged[$key] ?? null, $item);
        }

        return $merged;
    }
}
