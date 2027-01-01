<?php

declare(strict_types=1);

use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder;
use Hypervel\Support\Collection;

function iterate(Builder $query, Collection $items, StreamableAgentResponse $stream): void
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
    $items->each(...);
    $items->each(fn ($item) => is_string($item));
    $items->each(fn () => static function () { return false; });
}
