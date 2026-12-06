<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\Generation\RequestMediaSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_reverse;

class RequestMediaSelectorTest extends TestCase
{
    public function testPatternsApplyOnlyToCompatibleBodies(): void
    {
        $selector = $this->selector(['*' => ['application/json']]);

        $this->assertNull($selector->select($this->operation('listItems'), []));
        $this->assertNull($selector->select($this->operation('uploadFile'), $this->content('application/octet-stream')));
        $this->assertSame('application/json', $selector->select($this->operation('deleteItems'), $this->content('*/*'))->value);
        $selector->validate();
    }

    public function testDifferentPreferenceListsCanSelectTheSameConcreteType(): void
    {
        $rules = [
            'delete*' => ['text/plain', 'application/json'],
            '*Items' => ['application/json'],
        ];
        $content = $this->content('application/json');

        foreach ([$rules, array_reverse($rules, preserve_keys: true)] as $ordered) {
            $selector = $this->selector($ordered);
            $this->assertSame('application/json', $selector->select($this->operation('deleteItems'), $content)->value);
            $selector->validate();
        }
    }

    public function testExactRulesResolvePatternConflictsWithoutMakingEligiblePatternsStale(): void
    {
        $selector = $this->selector([
            'delete*' => ['application/json'],
            '*Items' => ['text/plain'],
            'deleteItems' => ['application/xml'],
        ]);

        $this->assertSame('application/xml', $selector->select($this->operation('deleteItems'), $this->content('*/*'))->value);
        $selector->validate();
    }

    public function testEquivalentParameterSpellingsAgreeWithoutRegistrationOrderAffectingOutput(): void
    {
        $rules = ['delete*' => ['application/json;charset=UTF-8'], '*Items' => ['application/json;CHARSET="utf-8"']];
        $first = $this->selector($rules)->select($this->operation('deleteItems'), $this->content('*/*'));
        $second = $this->selector(array_reverse($rules, preserve_keys: true))->select($this->operation('deleteItems'), $this->content('*/*'));

        $this->assertSame($first->value, $second->value);
        $this->assertSame(MediaType::parse('application/json;charset=utf-8')->key(), $first->key());
    }

    public function testConflictingPatternsNeedAnExactOverride(): void
    {
        $selector = $this->selector(['delete*' => ['application/json'], '*Items' => ['text/plain']]);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Add an exact operation override');
        $selector->select($this->operation('deleteItems'), $this->content('*/*'));
    }

    #[DataProvider('inapplicableExactRules')]
    public function testInapplicableExactRulesDoNotFallBackToPatterns(array $types, array $preferences): void
    {
        $selector = $this->selector(['*' => ['application/json'], 'updateItem' => $preferences]);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('no applicable body or covering media candidate');
        $selector->select($this->operation('updateItem'), $this->content(...$types));
    }

    /**
     * Provide a missing body, incompatible media and a range without a concrete choice.
     */
    public static function inapplicableExactRules(): iterable
    {
        yield [[], ['application/json']];
        yield [['application/json'], ['text/plain']];
        yield [['*/*'], ['application/*']];
    }

    public function testPatternsMatchingOnlyBodilessOrIncompatibleOperationsAreStale(): void
    {
        $selector = $this->selector(['*' => ['application/json']]);
        $selector->select($this->operation('listItems'), []);
        $selector->select($this->operation('uploadFile'), $this->content('application/octet-stream'));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible operation body');
        $selector->validate();
    }

    public function testAnExactRuleAppliesAcrossSourcesAndAnUnknownIdIsStale(): void
    {
        $selector = $this->selector(['updateItem' => ['application/json'], 'missingItem' => ['application/json']]);
        $content = $this->content('*/*');

        $this->assertSame('application/json', $selector->select($this->operation('updateItem', 'one'), $content)->value);
        $this->assertSame('application/json', $selector->select($this->operation('updateItem', 'two'), $content)->value);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('[missingItem]');
        $selector->validate();
    }

    public function testUnmatchedOperationsLeaveDefaultSelectionToTheMediaSelector(): void
    {
        $selector = $this->selector(['updateItem' => ['application/json']]);

        $this->assertNull($selector->select($this->operation('createItem'), $this->content('text/plain')));
    }

    /**
     * Build frozen media preferences without unrelated package setup.
     */
    private function selector(array $rules): RequestMediaSelector
    {
        return new RequestMediaSelector('/sdk.php', array_map(
            static fn (array $types): array => array_map(MediaType::parse(...), $types),
            $rules,
        ), new MediaSelector);
    }

    /**
     * Create candidates whose schema interpretation is independent of policy selection.
     */
    private function content(string ...$types): array
    {
        $source = $this->operation('example')->rawSource;

        return array_map(static fn (string $type): MediaContent => new MediaContent(MediaType::parse($type), null, null, $source), $types);
    }

    /**
     * Describe a selected operation without loading provider schemas.
     */
    private function operation(string $identifier, string $source = 'service'): OperationMetadata
    {
        $location = new SourcePointer('/sdk.php', $source, '/api.json', '/paths/~1items/post');
        $target = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', $location->pointer));

        return new OperationMetadata($source, '/items', 'POST', $identifier, [], false, [], $target, $target, new PathItem($target, []));
    }
}
