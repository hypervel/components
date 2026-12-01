<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use PHPUnit\Framework\Attributes\DataProvider;

class SpecPatchTest extends TestCase
{
    public function testAppliesAssertedPatchesWithoutMutatingTheOriginalTree(): void
    {
        $location = new SourcePointer('/sdk/sdk.php', 'provider', '/sdk/api.yaml');
        $root = SourceNode::from((object) ['info' => (object) ['version' => 'wrong'], 'keep' => []], $location);
        $replacement = SpecPatch::replace('/info/version', 'wrong', 'v1', 'Correct provider version')->freeze($location);
        $changed = $replacement->apply($root);
        $added = SpecPatch::add('/info/title', 'Provider', 'Add missing title')->freeze($location)->apply($changed);
        $removed = SpecPatch::remove('/info/version', 'v1', 'Remove version')->freeze($location)->apply($added);

        $this->assertSame('wrong', $root->get('info')->get('version')->value);
        $this->assertSame('v1', $changed->get('info')->get('version')->value);
        $this->assertSame('/info/version', $changed->get('info')->get('version')->location->pointer);
        $this->assertSame('Provider', $removed->get('info')->get('title')->value);
        $this->assertNull($removed->get('info')->get('version'));
        $this->assertSame($root->get('keep'), $removed->get('keep'));
        $this->assertSame($root->get('info')->location, $removed->get('info')->location);
    }

    public function testFreezingSnapshotsMutableValuesAndIgnoresObjectMemberOrder(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $expected = (object) ['first' => 1, 'second' => 2];
        $value = (object) ['nested' => (object) ['key' => 'new']];
        $patch = SpecPatch::replace('/value', $expected, $value, 'Correct schema')->freeze($location);
        $expected->first = 9;
        $value->nested->key = 'changed';
        $root = SourceNode::from((object) ['value' => (object) ['second' => 2, 'first' => 1]], $location);
        $changed = $patch->apply($root);

        $this->assertSame('new', $changed->get('value')->get('nested')->get('key')->value);
        $this->assertSame(1, $root->get('value')->get('first')->value);
    }

    public function testUsesLiteralPointerTokensAndKeepsNullSeparateFromMissing(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $root = SourceNode::from((object) ['a/b~c' => (object) ['' => null], '~1' => 'literal'], $location);
        $changed = SpecPatch::replace('/a~1b~0c/', null, false, 'Replace explicit null')->freeze($location)->apply($root);
        $changed = SpecPatch::replace('/~01', 'literal', 'updated', 'Decode pointer once')->freeze($location)->apply($changed);

        $this->assertFalse($changed->get('a/b~c')->get('')->value);
        $this->assertSame('updated', $changed->get('~1')->value);
        $this->assertSame(SourceKind::Null, $root->get('a/b~c')->get('')->kind);
    }

    public function testArrayEditsRemainListsAndRetainUntouchedProvenance(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $root = SourceNode::from(['one', 'two', 'three'], $location);
        $removed = SpecPatch::remove('/0', 'one', 'Remove invalid choice')->freeze($location)->apply($root);
        $replaced = SpecPatch::replace('/0', 'two', 'second', 'Correct remaining choice')->freeze($location)->apply($removed);
        $appended = SpecPatch::add('/2', 'four', 'Append a choice')->freeze($location)->apply($replaced);
        $appended = SpecPatch::add('/-', 'five', 'Append another choice')->freeze($location)->apply($appended);

        $this->assertSame(['one', 'two', 'three'], $root->toNative());
        $this->assertSame(['second', 'three', 'four', 'five'], $appended->toNative());
        $this->assertSame(SourceKind::Array, $appended->kind);
        $this->assertSame($root->get(1), $removed->get(0));
        $this->assertSame('/1', $removed->get(0)->location->pointer);
        $this->assertSame('/3', $appended->get(3)->location->pointer);
    }

    public function testAllowsAnAssertedRootReplacement(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $root = SourceNode::from(null, $location);
        $changed = SpecPatch::replace('', null, (object) ['openapi' => '3.1.0'], 'Replace broken document')->freeze($location)->apply($root);

        $this->assertSame(SourceKind::Object, $changed->kind);
        $this->assertSame('3.1.0', $changed->get('openapi')->value);
        $this->assertSame(SourceKind::Null, $root->kind);
    }

    public function testMovesObjectMembersWithoutChangingValuesOrProvenance(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $root = SourceNode::from((object) [
            'old/path' => (object) ['get' => (object) ['operationId' => 'listUsers']],
            'new/path' => (object) [],
            'nullable' => null,
        ], $location);
        $operation = $root->get('old/path')->get('get');
        $changed = SpecPatch::move('/old~1path/get', '/new~1path/get', 'Correct endpoint')->freeze($location)->apply($root);
        $changed = SpecPatch::move('/nullable', '/new~1path/~0value', 'Move explicit null')->freeze($location)->apply($changed);

        $this->assertSame($operation, $root->get('old/path')->get('get'));
        $this->assertNull($changed->get('old/path')->get('get'));
        $this->assertSame($operation, $changed->get('new/path')->get('get'));
        $this->assertSame('/old~1path/get', $operation->location->pointer);
        $this->assertSame($root->get('nullable'), $changed->get('new/path')->get('~value'));
        $this->assertNull($changed->get('nullable'));
    }

    public function testLargeIntegerAssertionsCompareDigitsInsteadOfObjectIdentity(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');
        $root = SourceNode::from(['maximum' => BigInteger::fromString('18446744073709552000')], $location);
        $patch = SpecPatch::replace('/maximum', BigInteger::fromString('18446744073709552000'), PHP_INT_MAX, 'Correct provider limit');

        $this->assertSame(PHP_INT_MAX, $patch->freeze($location)->apply($root)->get('maximum')->value);
        $this->assertFalse($root->get('maximum')->equals(SourceNode::from('18446744073709552000', $location)));
    }

    #[DataProvider('invalidPatches')]
    public function testRejectsStaleOrInvalidPatches(SpecPatch $patch, mixed $input, string $message): void
    {
        $location = new SourcePointer('sdk.php', 'provider', 'api.json');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);

        $patch->freeze($location)->apply(SourceNode::from($input, $location));
    }

    /**
     * Cover asserted values, malformed pointers and reachable invalid targets.
     */
    public static function invalidPatches(): array
    {
        return [
            'stale replace' => [SpecPatch::replace('/a', 1, 2, 'Fix a'), ['a' => 9], 'expected value'],
            'stale remove' => [SpecPatch::remove('/a', 1, 'Fix a'), ['a' => 9], 'expected value'],
            'stale large integer' => [SpecPatch::remove('/a', BigInteger::fromString('18446744073709552000'), 'Fix a'), ['a' => BigInteger::fromString('18446744073709552001')], 'expected value'],
            'missing expected null' => [SpecPatch::replace('/a', null, 2, 'Fix a'), (object) [], 'expected value'],
            'existing null' => [SpecPatch::add('/a', 2, 'Add a'), ['a' => null], 'already exists'],
            'array occupied index' => [SpecPatch::add('/0', 'new', 'Add choice'), ['old'], 'already exists'],
            'array gap' => [SpecPatch::add('/2', 'new', 'Add choice'), ['old'], 'next index'],
            'array noncanonical index' => [SpecPatch::replace('/00', 'old', 'new', 'Fix choice'), ['old'], 'expected value'],
            'missing parent' => [SpecPatch::add('/a/b', 1, 'Add b'), (object) [], 'parent does not exist'],
            'scalar parent' => [SpecPatch::add('/a/b', 1, 'Add b'), ['a' => true], 'not an object or array'],
            'list versus object' => [SpecPatch::replace('/a', [], null, 'Fix a'), ['a' => (object) []], 'expected value'],
            'integer versus number' => [SpecPatch::replace('/a', 1, null, 'Fix a'), ['a' => 1.0], 'expected value'],
            'bad pointer' => [SpecPatch::add('a', 1, 'Add a'), [], 'Invalid patch pointer'],
            'bad escape' => [SpecPatch::add('/a~2', 1, 'Add a'), [], 'Invalid patch pointer'],
            'empty description' => [SpecPatch::add('/a', 1, ' '), [], 'needs a description'],
            'add root' => [SpecPatch::add('', [], 'Replace root'), [], 'Only replace'],
            'remove root' => [SpecPatch::remove('', [], 'Remove root'), [], 'Only replace'],
            'missing move source' => [SpecPatch::move('/missing', '/new', 'Move member'), (object) [], 'source does not exist'],
            'occupied move destination' => [SpecPatch::move('/old', '/new', 'Move member'), (object) ['old' => 1, 'new' => null], 'already exists'],
            'missing move parent' => [SpecPatch::move('/old', '/missing/new', 'Move member'), (object) ['old' => 1], 'parent does not exist'],
            'array move source' => [SpecPatch::move('/0', '/new', 'Move member'), ['value'], 'source must be an object member'],
            'array move destination' => [SpecPatch::move('/old', '/list/-', 'Move member'), (object) ['old' => 1, 'list' => []], 'destination must be an object member'],
            'move source root' => [SpecPatch::move('', '/new', 'Move root'), (object) [], 'document root'],
            'move destination root' => [SpecPatch::move('/old', '', 'Move root'), (object) ['old' => 1], 'document root'],
            'move self' => [SpecPatch::move('/old', '/old', 'Move self'), (object) ['old' => 1], 'own source or subtree'],
            'move subtree' => [SpecPatch::move('/old', '/old/child', 'Move into self'), (object) ['old' => (object) []], 'own source or subtree'],
            'bad move source escape' => [SpecPatch::move('/old~2', '/new', 'Move member'), (object) [], 'Invalid patch pointer'],
        ];
    }
}
