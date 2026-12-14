<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\PaginationConfiguration;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\PaginationCompiler;
use Hypervel\SdkGenerator\Generation\PaginationSelector;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledPagination;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PaginationResponse;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseStatus;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseValue;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaPath;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityRequirements;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;

use function array_reverse;
use function compact;

class PaginationSelectorTest extends TestCase
{
    use VerifiesDoubles;

    public function testPatternsSkipIncompatibleOperationsAndReportWhy(): void
    {
        $configuration = Pagination::page()->freeze('/sdk.php');
        $selector = new PaginationSelector('/sdk.php', [$this->rule('*', $configuration)]);
        $operation = $this->operation();
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->with(Argument::same($operation), Argument::same($configuration))->returns('No item list.');
        $compiler->expects('validate')->never();

        $this->assertNull($selector->select($operation, $compiler));
        $this->assertStringContainsString('No item list.', $selector->warnings()[0]);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible operation');
        $selector->validate();
    }

    public function testExactIncompatibilityFailsImmediately(): void
    {
        $configuration = Pagination::page()->freeze('/sdk.php');
        $selector = new PaginationSelector('/sdk.php', [$this->rule('listItems', $configuration)]);
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->returns('No item list.');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('No item list.');
        $selector->select($this->operation(), $compiler);
    }

    public function testQualifiedExactRuleWinsAndOnlyTheWinnerConsumesTypes(): void
    {
        $page = Pagination::page()->freeze('/sdk.php');
        $offset = Pagination::offset()->freeze('/sdk.php');
        $cursor = Pagination::cursor(nextCursor: 'next')->freeze('/sdk.php');
        $rules = [$this->rule('*', $page), $this->rule('listItems', $offset), $this->rule('listItems', $cursor, 'service')];

        foreach ([$rules, array_reverse($rules)] as $ordered) {
            $selector = new PaginationSelector('/sdk.php', $ordered);
            $operation = $this->operation();
            $selected = $this->compiled($operation, $cursor);
            $compiler = Double::for(PaginationCompiler::class)->strict();
            $compiler->expects('probe')->with(Argument::same($operation), Argument::same($page))->returns($this->compiled($operation, $page));
            $compiler->expects('probe')->with(Argument::same($operation), Argument::same($offset))->returns($this->compiled($operation, $offset));
            $compiler->expects('probe')->with(Argument::same($operation), Argument::same($cursor))->returns($selected);
            $compiler->expects('validate')->with(Argument::same($operation), Argument::same($selected));

            $this->assertSame($selected, $selector->select($operation, $compiler));
            $selector->validate();
        }
    }

    public function testCompetingPatternsFailWithoutAnExactOverride(): void
    {
        $page = Pagination::page()->freeze('/sdk.php');
        $offset = Pagination::offset()->freeze('/sdk.php');
        $selector = new PaginationSelector('/sdk.php', [$this->rule('list*', $page), $this->rule('*Items', $offset)]);
        $operation = $this->operation();
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->with(Argument::same($operation), Argument::same($page))->returns($this->compiled($operation, $page));
        $compiler->expects('probe')->with(Argument::same($operation), Argument::same($offset))->returns($this->compiled($operation, $offset));
        $compiler->expects('validate')->never();

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Add an exact operation override');
        $selector->select($operation, $compiler);
    }

    public function testQualifiedOverrideCanReplaceAnInapplicableGenericExactRule(): void
    {
        $generic = Pagination::page(items: 'items')->freeze('/sdk.php');
        $qualified = Pagination::page(items: 'data')->freeze('/sdk.php');
        $selector = new PaginationSelector('/sdk.php', [$this->rule('listItems', $generic), $this->rule('listItems', $qualified, 'service')]);
        $operation = $this->operation();
        $selected = $this->compiled($operation, $qualified);
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->with(Argument::same($operation), Argument::same($generic))->returns('No items member.');
        $compiler->expects('probe')->with(Argument::same($operation), Argument::same($qualified))->returns($selected);
        $compiler->expects('validate')->with(Argument::same($operation), Argument::same($selected));

        $this->assertSame($selected, $selector->select($operation, $compiler));
    }

    public function testEquivalentPatternsSelectTheSameSpellingRegardlessOfRegistrationOrder(): void
    {
        $first = Pagination::links()->nextLinkHeader('X-Next')->freeze('/sdk.php');
        $second = Pagination::links()->nextLinkHeader('x-next')->freeze('/sdk.php');
        $rules = [$this->rule('list*', $first), $this->rule('*Items', $second)];
        $operation = $this->operation();
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->times(2)->with(Argument::same($operation), Argument::same($first))->returns($this->compiled($operation, $first));
        $compiler->expects('probe')->times(2)->with(Argument::same($operation), Argument::same($second))->returns($this->compiled($operation, $second));
        $compiler->expects('validate')->times(2);

        $forward = (new PaginationSelector('/sdk.php', $rules))->select($operation, $compiler);
        $reverse = (new PaginationSelector('/sdk.php', array_reverse($rules)))->select($operation, $compiler);

        $this->assertSame($forward->configuration, $reverse->configuration);
    }

    public function testSourceQualificationDoesNotMatchAnotherSource(): void
    {
        $selector = new PaginationSelector('/sdk.php', [$this->rule('*', Pagination::page()->freeze('/sdk.php'), 'other')]);
        $compiler = Double::for(PaginationCompiler::class)->strict();
        $compiler->expects('probe')->never();

        $this->assertNull($selector->select($this->operation(), $compiler));
        $this->assertSame([], $selector->warnings());
        $this->expectException(InvalidDefinitionException::class);
        $selector->validate();
    }

    /**
     * Describe a rule in the frozen definition's ordinary shape.
     */
    private function rule(string $operation, PaginationConfiguration $value, ?string $source = null): array
    {
        return compact('operation', 'source', 'value');
    }

    /**
     * Supply a compiled response without involving schema compilation in selector tests.
     */
    private function compiled(CompiledOperation $operation, PaginationConfiguration $configuration): CompiledPagination
    {
        $response = new CompiledResponse(new ResponseStatus('200', []), null, [], new ResponseValue(ResponseDecoder::Json));
        $items = new SchemaPath([], [], new SchemaUse($operation->source->rawSource, SchemaDirection::Output));

        return new CompiledPagination($configuration, [], [new PaginationResponse($response, $items, [])]);
    }

    /**
     * Identify a selected operation independently of protocol compilation.
     */
    private function operation(): CompiledOperation
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/paths/~1items/get');
        $target = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', $location->pointer));
        $source = new OperationMetadata('service', '/items', 'GET', 'listItems', [], false, [], $target, $target, new PathItem($target, []));

        return new CompiledOperation($source, null, [], [], null, new ResponseSet([], []), null, new SecurityRequirements([], AuthRequirement::Public, $target), null, Transport::Ordinary);
    }
}
