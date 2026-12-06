<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\OperationGrouper;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function strtr;

class OperationGrouperTest extends TestCase
{
    #[DataProvider('defaultGroups')]
    public function testDefaultsPreserveTagLabelsAndUseStablePathSegments(string $path, array $tags, string $expected): void
    {
        $operation = $this->operation('listValues', $path, $tags);
        $groups = (new OperationGrouper)->group([$operation], (new Grouping)->freeze('/sdk/sdk.php'));

        $this->assertSame([$expected], $groups[$operation->key()][0]->segments);
        $this->assertSame($tags, $operation->tags);
    }

    /**
     * Supply literal tag and path fallback cases.
     */
    public static function defaultGroups(): iterable
    {
        yield 'first tag' => ['/pets', ['Pets', 'Animals'], 'Pets'];
        yield 'tag punctuation' => ['/droplets', ['Compute / Droplets'], 'Compute / Droplets'];
        yield 'empty tag stays a label' => ['/pets', [''], ''];
        yield 'untagged' => ['/pets/{id}', [], 'pets'];
        yield 'skip parameter segment' => ['/{tenant}/pets', [], 'pets'];
        yield 'skip partial parameter segment' => ['/v{version}/pets', [], 'pets'];
        yield 'literal version is not guessed away' => ['/v2/pets', [], 'v2'];
        yield 'root' => ['/', [], 'Root'];
        yield 'parameters only' => ['/{tenant}/{id}', [], 'Root'];
    }

    public function testAllTagsRetainsOnePrimaryAndDoesNotDuplicateRepeatedTags(): void
    {
        $operation = $this->operation('listPets', '/pets', ['Pets', 'Animals', 'Pets']);
        $configuration = (new Grouping)->allTags()->primaryTag('listPets', 'Animals')->freeze('/sdk/sdk.php');
        $groups = (new OperationGrouper)->group([$operation], $configuration);

        $this->assertSame([['Animals'], ['Pets']], array_map(static fn (ResourcePath $path): array => $path->segments, $groups[$operation->key()]));
        $this->assertSame(['Pets', 'Animals', 'Pets'], $operation->tags);
    }

    public function testCallbackCanSelectAHierarchyOrFallBackWithoutPersistingState(): void
    {
        $pods = $this->operation('listPods', '/pods', ['Pods'], 'core');
        $pets = $this->operation('listPets', '/pets', ['Pets']);
        $configuration = (new Grouping)->resolveUsing(static fn (OperationMetadata $operation): ?ResourcePath => $operation->source === 'core'
            ? ResourcePath::make('Core', 'V1', 'Pods')
            : null)->freeze('/sdk/sdk.php');
        $grouper = new OperationGrouper;
        $groups = $grouper->group([$pods, $pets], $configuration);

        $this->assertSame(['Core', 'V1', 'Pods'], $groups[$pods->key()][0]->segments);
        $this->assertSame(['Pets'], $groups[$pets->key()][0]->segments);
        $this->assertEquals($groups, $grouper->group([$pets, $pods], $configuration));
        $this->assertSame(['Pods'], $grouper->group([$pods], (new Grouping)->freeze('/sdk/sdk.php'))[$pods->key()][0]->segments);
    }

    public function testSharedOperationIdsStillHaveSeparateRouteGroups(): void
    {
        $first = $this->operation('listPets', '/pets', ['Pets']);
        $second = $this->operation('listPets', '/archived/pets', ['Pets']);
        $groups = (new OperationGrouper)->group([$first, $second], (new Grouping)->freeze('/sdk/sdk.php'));

        $this->assertCount(2, $groups);
        $this->assertArrayHasKey($first->key(), $groups);
        $this->assertArrayHasKey($second->key(), $groups);
    }

    public function testUnknownOperationOverridesSuggestSelectedNames(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no selected operation');
        $this->expectExceptionMessage('Available names: listPets.');

        (new OperationGrouper)->group([$this->operation('listPets', '/pets', ['Pets'])], (new Grouping)->primaryTag('listPet', 'Pets')->freeze('/sdk/sdk.php'));
    }

    public function testPrimaryTagMustBeDeclaredOnEveryMatchingOccurrence(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('is not declared');
        $this->expectExceptionMessage('Available names: Archived.');

        (new OperationGrouper)->group([
            $this->operation('listPets', '/pets', ['Pets']),
            $this->operation('listPets', '/archived/pets', ['Archived']),
        ], (new Grouping)->primaryTag('listPets', 'Pets')->freeze('/sdk/sdk.php'));
    }

    /**
     * Build selection metadata without loading a request or response schema.
     */
    private function operation(string $identifier, string $path, array $tags, string $source = 'provider'): OperationMetadata
    {
        $location = new SourcePointer('/sdk/sdk.php', $source, '/sdk/api.json', '/paths/' . strtr($path, ['~' => '~0', '/' => '~1']) . '/get');
        $target = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress($location->file, $location->pointer));

        return new OperationMetadata($source, $path, 'GET', $identifier, $tags, false, [], $target, $target, new PathItem($target, []));
    }
}
