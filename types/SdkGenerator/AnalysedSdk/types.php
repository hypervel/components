<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk;

use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadData;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadInput;
use Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Requests\Nodes\ListNodes;

use function PHPStan\Testing\assertType;

/**
 * Check consumer-visible native and PHPDoc types on the generated fixture.
 */
function generatedTypes(PayloadData $response, PayloadInput $input): void
{
    assertType('Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Identifier', $response->id);
    assertType('Hypervel\Support\CarbonImmutable', $response->createdAt);
    assertType('list<Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData|null>', $response->children);
    assertType('array<Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData|null>', $response->byName);
    assertType('string|null', $response->note);
    assertType('Hypervel\Data\Optional|string|null', $input->note);
    assertType('Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\State|string|null', $response->state);
    assertType('Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Enums\Priority|null', $response->priority);
    assertType('int|string|null', $response->scalar);
    assertType('list{0?: int, 1?: float}|null', $response->coordinates);
    assertType('stdClass', $input->toWire());
}

/**
 * Keep typed requests, resource responses and paginator items precise at call sites.
 */
function generatedRequestTypes(AnalysedSdkConnector $connector, ListNodes $request, PayloadInput $input): void
{
    assertType('Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\PayloadData', $connector->payload()->createPayload(1, $input)->dto());
    assertType('list<Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData|null>', $connector->nodes()->listNodes()->dto());
    assertType('list<Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData|null>', $connector->send($request)->dto());
    assertType('iterable<int, Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data\NodeData|null>', $request->paginate($connector)->items());
}
