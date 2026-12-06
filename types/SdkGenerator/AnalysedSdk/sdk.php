<?php

declare(strict_types=1);

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Identifier;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\ProviderResponse;

return SdkDefinition::make(
    source: __DIR__ . '/resources/openapi.json',
    namespace: 'Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk',
)->types(static function (TypeMapping $types): void {
    $types->enum('State', EnumMode::Open);
    $types->schema('Identifier', ExternalType::make(Identifier::class)
        ->hydrateUsing(Identifier::class, 'fromString')
        ->serializeUsing('toString'));
})->defaultResponse(ResponseMapping::make()->response(ProviderResponse::class))
    ->response('readRaw', ResponseMapping::make()->stream()->servedAs('application/json'))
    ->response('watchNodes', ResponseMapping::make()->jsonLines())
    ->response('listNodes', ResponseMapping::make()->path('items'))
    ->response('listStatusHoles', ResponseMapping::make()->statuses(200, '2XX', 'default'))
    ->pagination('listStatusHoles', Pagination::offset()->totalResultsHeader('X-Total')->perPageLimit(10))
    ->pagination('listPages', Pagination::page(perPageParameter: null, firstPage: 0)->currentPageHeader('X-Page')->totalPagesHeader('X-Pages')->emptyOn(204))
    ->pagination('listOffsets', Pagination::offset()->totalResultsHeader('X-Total')->perPageLimit(10))
    ->pagination('listLinks', Pagination::linkHeader(pageParameter: null, perPageParameter: null)->emptyOn(204))
    ->pagination('listNext', Pagination::links(pageParameter: null, perPageParameter: null)->nextLinkHeader('X-Next')->lastLinkHeader('X-Last'))
    ->pagination('listRelations', Pagination::linkRelations(items: 'items', pageParameter: null, perPageParameter: null))
    ->pagination('listNumbered', Pagination::page(items: 'items', perPageParameter: null, links: 'links')->emptyItemsWhenMissing())
    ->pagination('listNodes', Pagination::cursor(perPageParameter: null, items: 'items', nextCursor: 'next')->stopWhen('done'));
