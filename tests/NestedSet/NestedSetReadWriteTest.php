<?php

declare(strict_types=1);

namespace Hypervel\Tests\NestedSet;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\NestedSet\HasNode;
use Hypervel\NestedSet\NestedSet;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function array_values;
use function str_starts_with;
use function touch;

class NestedSetReadWriteTest extends TestCase
{
    private string $temporaryDirectory;

    private string $databasePath;

    protected function setUp(): void
    {
        $this->temporaryDirectory = ParallelTesting::tempDir('NestedSetReadWriteTest');
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);
        mkdir($this->temporaryDirectory, 0777, true);
        $this->databasePath = $this->temporaryDirectory . '/database.sqlite';
        touch($this->databasePath);

        parent::setUp();

        Schema::connection('nested_set_split')->create(
            'nested_set_split_nodes',
            static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                NestedSet::columns($table);
            },
        );

        DB::connection('nested_set_split')
            ->table('nested_set_split_nodes')
            ->insert([
                ['id' => 1, 'name' => 'first root', '_lft' => 1, '_rgt' => 6, 'parent_id' => null, 'depth' => 0],
                ['id' => 2, 'name' => 'first child', '_lft' => 2, '_rgt' => 3, 'parent_id' => 1, 'depth' => 1],
                ['id' => 4, 'name' => 'second child', '_lft' => 4, '_rgt' => 5, 'parent_id' => 1, 'depth' => 1],
                ['id' => 3, 'name' => 'second root', '_lft' => 7, '_rgt' => 8, 'parent_id' => null, 'depth' => 0],
            ]);
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('database.connections.nested_set_split', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'read' => ['database' => $this->databasePath],
            'write' => ['database' => $this->databasePath],
            'sticky' => false,
            'foreign_key_constraints' => true,
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge('nested_set_split');
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    public function testStructuralQueriesRespectTheParentAlias(): void
    {
        $roots = NestedSetReadWriteNode::on('nested_set_split')
            ->from('nested_set_split_nodes', 'nodes')
            ->whereIsRoot()
            ->has('descendants')
            ->modelKeys();

        $this->assertSame([1], $roots);
    }

    public function testOrdinaryLookupsUseTheReplicaAndMutationReadsUseTheWriter(): void
    {
        $connection = DB::connection('nested_set_split');
        $connection->enableQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->findOrFail(1);

        $this->assertSame('read', $connection->getQueryLog()[0]['readWriteType']);

        $connection->flushQueryLog();

        $this->assertSame(
            1,
            NestedSetReadWriteNode::on('nested_set_split')->depthForPosition(2),
        );

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'read');

        $connection->flushQueryLog();

        $this->assertSame(
            1,
            NestedSetReadWriteNode::on('nested_set_split')
                ->useWritePdo()
                ->depthForPosition(2),
        );

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        $this->assertSame(
            [2, 4],
            NestedSetReadWriteNode::on('nested_set_split')->whereDescendantOf(1)->orderBy('id')->pluck('id')->all(),
        );

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'read');

        $connection->flushQueryLog();

        $this->assertSame(
            [2, 4],
            NestedSetReadWriteNode::on('nested_set_split')
                ->useWritePdo()
                ->whereDescendantOf(1)
                ->orderBy('id')
                ->pluck('id')
                ->all(),
        );

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->moveNode(3, 2);

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $child = NestedSetReadWriteNode::on('nested_set_split')->findOrFail(2);
        $parent = NestedSetReadWriteNode::on('nested_set_split')->findOrFail(3);
        $connection->flushQueryLog();

        $child->appendToNode($parent)->save();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->table('nested_set_split_nodes')
            ->where('id', '=', 2)
            ->update(['parent_id' => null]);
        $connection->flushQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->fixTree();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');
    }

    #[DataProvider('diagnosticMethods')]
    public function testDiagnosticsUseTheWriterOnlyWhenRequested(string $method): void
    {
        $connection = DB::connection('nested_set_split');
        $connection->enableQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->{$method}();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'read');

        $connection->flushQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->useWritePdo()->{$method}();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');
    }

    /**
     * Get the tree diagnostic methods.
     */
    public static function diagnosticMethods(): array
    {
        return [
            'count errors' => ['countErrors'],
            'is broken' => ['isBroken'],
        ];
    }

    public function testModelMutationSelectionsUseTheWriter(): void
    {
        $connection = DB::connection('nested_set_split');
        $connection->enableQueryLog();

        $parent = (new NestedSetReadWriteNode)->setConnection('nested_set_split');
        $parent->setRawAttributes([
            'id' => 1,
            '_lft' => 1,
            '_rgt' => 6,
            'parent_id' => null,
        ]);
        $newNode = (new NestedSetReadWriteNode)->setConnection('nested_set_split');
        $newNode->name = 'positioned child';
        $newNode->appendToNode($parent)->save();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        $newRoot = (new NestedSetReadWriteNode)->setConnection('nested_set_split');
        $newRoot->name = 'third root';
        $newRoot->saveAsRoot();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        $newChild = (new NestedSetReadWriteNode)->setConnection('nested_set_split');
        $newChild->name = 'new child';
        $newChild->parent_id = 1;
        $newChild->save();

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $node = NestedSetReadWriteNode::on('nested_set_split')->findOrFail(4);
        $connection->flushQueryLog();

        $this->assertTrue($node->up());
        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        $this->assertTrue($node->down());
        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $root = NestedSetReadWriteEventedNode::on('nested_set_split')->findOrFail(1);
        $connection->flushQueryLog();

        $this->assertTrue($root->delete());
        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');
    }

    #[TestWith(['moveNode', [2, 6]])]
    #[TestWith(['makeGap', [1, 2]])]
    #[TestWith(['fixTree', []])]
    #[TestWith(['rebuildTree', [[]]])]
    public function testStructuralWritesRejectReaderQueriesBeforeSql(string $method, array $arguments): void
    {
        $name = 'nested_set_split::read';
        $query = DB::usingConnection($name, static fn () => NestedSetReadWriteNode::query());
        $connection = DB::connection($name);
        $connection->enableQueryLog();
        try {
            $this->assertThrows(static fn () => $query->{$method}(...$arguments), InvalidArgumentException::class, $name);
            $this->assertSame([], $connection->getQueryLog());
        } finally {
            DB::purge($name);
        }
    }

    public function testTreeOperationsKeepTheDatabaseSelectedWhenTheQueryWasBuilt(): void
    {
        $query = DB::usingConnection('nested_set_split', static fn () => NestedSetReadWriteNode::query());
        $query->rebuildTree([['name' => 'new root']]);
        $this->assertTrue(NestedSetReadWriteNode::on('nested_set_split')->where('name', 'new root')->exists());
        $this->assertSame(0, $query->fixTree());
    }

    public function testNewSubtreeNodesRollBackWithTheRootsWriterTransaction(): void
    {
        DB::connection('nested_set_split')->statement('PRAGMA busy_timeout = 50');
        $writer = DB::connection('nested_set_split::write');
        $writer->beginTransaction();

        try {
            $root = NestedSetReadWriteNode::on('nested_set_split::write')->findOrFail(3);
            NestedSetReadWriteNode::on('nested_set_split')->rebuildSubtree($root, [
                ['name' => 'child', 'children' => [['name' => 'grandchild']]],
            ]);
            $this->assertSame(6, $writer->table('nested_set_split_nodes')->count());
        } finally {
            $writer->rollBack();
        }

        $this->assertSame(4, $writer->table('nested_set_split_nodes')->count());
    }

    public function testRepairAndRebuildSelectionsUseTheWriter(): void
    {
        $connection = DB::connection('nested_set_split');
        $connection->enableQueryLog();
        $root = NestedSetReadWriteNode::on('nested_set_split')->findOrFail(1);
        $connection->flushQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->fixSubtree($root);

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');

        $connection->flushQueryLog();

        NestedSetReadWriteNode::on('nested_set_split')->rebuildTree([]);

        $this->assertSelectQueriesUseConnection($connection->getQueryLog(), 'write');
    }

    private function assertSelectQueriesUseConnection(array $queries, string $readWriteType): void
    {
        $selects = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_starts_with($query['query'], 'select '),
        ));

        $this->assertNotEmpty($selects);

        foreach ($selects as $query) {
            $this->assertSame($readWriteType, $query['readWriteType']);
        }
    }
}

class NestedSetReadWriteNode extends Model
{
    use HasNode;

    public bool $timestamps = false;

    protected ?string $table = 'nested_set_split_nodes';

    protected array $fillable = ['name'];
}

class NestedSetReadWriteEventedNode extends NestedSetReadWriteNode
{
    protected function shouldFireDescendantEvents(): bool
    {
        return true;
    }
}
