<?php

declare(strict_types=1);

use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Collection;

function iterate(Builder $query, Collection $items, StreamableAgentResponse $stream, ?Collection $optional, ?Builder $builder): void
{
    $query->each(fn () => false);
    Model::eachById(fn () => false);
    $query->chunkMap(fn ($row) => $row);
    $items->each(function ($item) {
        if ($item) {
            return false;
        }
    });
    $items->eachSpread(callback: fn () => false);
    $stream->each(fn () => false);
    $optional?->each(fn () => false);
    null?->each(fn () => false);
    $optional?->filter(fn ($item) => true)->each(fn () => false);
    $builder?->whereNull('email')->eachById(fn () => false);
    $items->each(...);
    $items->each(fn ($item) => is_string($item));
    $items->each(fn () => static function () { return false; });
}
