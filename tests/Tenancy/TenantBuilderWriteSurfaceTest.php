<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\NestedSet\Eloquent\QueryBuilder as NestedSetQueryBuilder;
use Hypervel\NestedSet\Integrations\Tenancy\TenantNestedSetBuilder;
use Hypervel\Tenancy\Models\Builders\TenantEloquentBuilder;
use Hypervel\Tenancy\Models\Builders\TenantRootBuilder;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;

use function array_diff;
use function array_fill_keys;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function ksort;
use function preg_split;
use function sort;
use function trim;

class TenantBuilderWriteSurfaceTest extends TestCase
{
    private const string QUERY_BUILDER_PUBLIC_METHODS = <<<'METHODS'
__call __callStatic __construct addBinding addCursorPaginationConditions addNestedHavingQuery addNestedWhereQuery addSelect addWhereExistsQuery
afterQuery aggregate applyAfterQueryCallbacks applyBeforeQueryCallbacks average avg beforeQuery canIterateById castBinding
chunk chunkById chunkByIdDesc chunkMap cleanBindings clone cloneWithout cloneWithoutBindings copyFromClause
count crossJoin crossJoinSub cursor cursorPaginate dd ddRawSql decrement
decrementEach delete distinct doesntExist doesntExistOr dump dumpRawSql dynamicWhere
each eachById ensureLimitedIterationOrdersById exists existsOr explain fetchUsing find findOr
first firstOrFail flushMacros flushState forNestedWhere forPage forPageAfterId forPageBeforeId
forceIndex from fromRaw fromSub get getBindings getColumns getConnection
getCountForPagination getDefaultSelectColumn getForModels getFromAlias getGrammar getKeysetOutputColumn getLimit getOffset getProcessor getRawBindings groupBy groupByRaw
groupLimit hasMacro having havingBetween havingNested havingNotBetween havingNotNull havingNull
havingRaw identifiedBy ignoreIndex implode inOrderOf inRandomOrder increment incrementEach insert
insertGetId insertOrIgnore insertOrIgnoreReturning insertOrIgnoreUsing insertReturning insertUsing join joinLateral joinSub
joinWhere latest lazy lazyById lazyByIdDesc leftJoin leftJoinLateral leftJoinSub
leftJoinWhere limit lock lockForNoKeyUpdate lockForUpdate macro macroCall max mergeBindings
mergeWheres min mixin newQuery numericAggregate offset oldest orHaving
orHavingBetween orHavingNotBetween orHavingNotNull orHavingNull orHavingRaw orWhere orWhereAfterToday orWhereAll
orWhereAny orWhereBeforeToday orWhereBetween orWhereBetweenColumns orWhereBinary orWhereColumn orWhereDate orWhereDay orWhereExists
orWhereFullText orWhereFuture orWhereIn orWhereIntegerInRaw orWhereIntegerNotInRaw orWhereJsonContains orWhereJsonContainsKey orWhereJsonDoesntContain
orWhereJsonDoesntContainKey orWhereJsonDoesntOverlap orWhereJsonLength orWhereJsonOverlaps orWhereLike orWhereMonth orWhereNone orWhereNot
orWhereNotBetween orWhereNotBetweenColumns orWhereNotBinary orWhereNotExists orWhereNotIn orWhereNotLike orWhereNotNull orWhereNowOrFuture orWhereNowOrPast
orWhereNull orWhereNullSafeEquals orWherePast orWhereRaw orWhereRowValues orWhereTime orWhereToday orWhereTodayOrAfter
orWhereTodayOrBefore orWhereValueBetween orWhereValueNotBetween orWhereVectorDistanceLessThan orWhereYear orderBy orderByDesc orderByRaw
orderByVectorDistance orderedChunkById paginate pipe pluck pluckWithColumn prepareCursorOrdering prepareRelationshipSubquery prepareValueAndOperator prioritizeKeysetOrders raw rawValue
reorder reorderDesc requireWriter restoreKeysetOrdersFrom rightJoin rightJoinSub rightJoinWhere select selectExpression selectRaw
selectSub selectVectorDistance setBindings sharedLock simplePaginate skip skipLocked sole soleValue
straightJoin straightJoinSub straightJoinWhere sum supportsAttributeRows take tap timeout toRawSql
toSql truncate union unionAll unless update updateFrom updateOrInsert
upsert useIndex useWritePdo value when where whereAfterToday whereAll
whereAny whereBeforeToday whereBetween whereBetweenColumns whereBinary whereColumn whereDate whereDay whereExists
whereFullText whereFuture whereIn whereIntegerInRaw whereIntegerNotInRaw whereJsonContains whereJsonContainsKey whereJsonDoesntContain
whereJsonDoesntContainKey whereJsonDoesntOverlap whereJsonLength whereJsonOverlaps whereLike whereMonth whereNested whereNone
whereNot whereNotBetween whereNotBetweenColumns whereNotBinary whereNotExists whereNotIn whereNotLike whereNotNull whereNowOrFuture
whereNowOrPast whereNull whereNullSafeEquals wherePast whereRaw whereRowValues whereTime whereToday
whereTodayOrAfter whereTodayOrBefore whereValueBetween whereValueNotBetween whereVectorDistanceLessThan whereVectorSimilarTo whereYear
METHODS;

    private const string ELOQUENT_BUILDER_PUBLIC_METHODS = <<<'METHODS'
__call __callStatic __clone __construct __get afterQuery applyAfterQueryCallbacks applyForceDeleteScopes applyScopeCallback applyScopes
asArray baseSole chunk chunkById chunkByIdDesc chunkForArrayReader chunkMap clone cloneWithout cloneWithoutBindings create createOrFirst
createQuietly cursor cursorPaginate decrement decrementEach delete doesntHave doesntHaveMorph
each eachById eagerLoadArguments eagerLoadRelations ensureCanCreateOrFirst except fillAndInsert fillAndInsertGetId fillAndInsertOrIgnore fillForInsert
find findMany findOr findOrFail findOrNew findSole first firstOr
firstOrCreate firstOrFail firstOrNew firstWhere flushState forceCreate forceCreateQuietly forceDelete
fromQuery get getEagerLoads getForArrayReader getGlobalMacro getLimit getMacro getModel getModels
getOffset getQuery getRelation getSourceName has hasGlobalMacro hasMacro hasMorph hasNamedScope
hydrate increment incrementEach incrementOrCreate latest lazy lazyById lazyByIdDesc
make mergeConstraintsFrom modelKeys newModelInstance newQuery oldest onClone onDelete orDoesntHave orDoesntHaveMorph
orHas orHasMorph orWhere orWhereAttachedTo orWhereBelongsTo orWhereDoesntHave orWhereDoesntHaveMorph orWhereDoesntHaveRelation
orWhereHas orWhereHasMorph orWhereKey orWhereKeyNot orWhereMorphDoesntHaveRelation orWhereMorphRelation orWhereMorphedTo orWhereNot orWhereNotMorphedTo orWhereRelation
orderedChunkById paginate pipe pluck qualifyColumn qualifyColumns removedScopes scopes
setEagerLoads setModel setQuery simplePaginate sole soleValue tap toBase
touch unless update updateFrom updateOrCreate upsert value valueOrFail when
where whereAttachedTo whereBelongsTo whereDoesntHave whereDoesntHaveMorph whereDoesntHaveRelation whereHas whereHasMorph
whereKey whereKeyNot whereMorphDoesntHaveRelation whereMorphRelation whereMorphedTo whereNot whereNotMorphedTo whereRelation
with withAggregate withAttributes withAvg withCasts withCount withExists withGlobalScope withJoined
withMax withMin withOnly withSavepointIfNeeded withSum withWhereHas withWhereRelation without
withoutEagerLoad withoutEagerLoads withoutGlobalScope withoutGlobalScopes withoutGlobalScopesExcept
METHODS;

    private const string NESTED_SET_QUERY_BUILDER_PUBLIC_METHODS = <<<'METHODS'
ancestorsAndSelf ancestorsOf applyNestedSetScope countErrors defaultOrder depthForPosition descendantsAndSelf descendantsOf
fixSubtree fixTree getNodeData getPlainNodeData getTotalErrors hasChildren hasParent isBroken leaves makeGap
moveNode orWhereAncestorOf orWhereDescendantOf orWhereNodeBetween orWhereNotDescendantOf rebuildSubtree rebuildTree reversed
root whereAncestorOf whereAncestorOrSelf whereDescendantOf whereDescendantOrSelf whereIsAfter whereIsBefore whereIsLeaf
whereIsRoot whereNodeBetween whereNotDescendantOf withDepth withoutRoot
METHODS;

    /**
     * Nested set structural writes that update the base query directly or own a repair.
     *
     * @var list<string>
     */
    private const array NESTED_SET_DIRECT_MUTATIONS = [
        'fixTree',
        'makeGap',
        'moveNode',
        'rebuildTree',
    ];

    /**
     * Nested set structural writes that delegate to a direct mutation.
     *
     * @var list<string>
     */
    private const array NESTED_SET_FUNNEL_MUTATIONS = [
        'fixSubtree',
        'rebuildSubtree',
    ];

    /**
     * Query-builder methods that execute database mutations.
     *
     * @var list<string>
     */
    private const array QUERY_BUILDER_MUTATIONS = [
        'decrement',
        'decrementEach',
        'delete',
        'increment',
        'incrementEach',
        'insert',
        'insertGetId',
        'insertOrIgnore',
        'insertOrIgnoreReturning',
        'insertOrIgnoreUsing',
        'insertReturning',
        'insertUsing',
        'truncate',
        'update',
        'updateFrom',
        'updateOrInsert',
        'upsert',
    ];

    /**
     * Eloquent-only mutations that execute without a guarded virtual funnel.
     *
     * @var list<string>
     */
    private const array ELOQUENT_DIRECT_MUTATIONS = [
        'forceDelete',
        'touch',
    ];

    /**
     * Eloquent-only mutations guarded by model events or a virtual builder method.
     *
     * @var list<string>
     */
    private const array ELOQUENT_FUNNEL_MUTATIONS = [
        'create',
        'createOrFirst',
        'fillAndInsert',
        'fillAndInsertGetId',
        'fillAndInsertOrIgnore',
        'firstOrCreate',
        'forceCreate',
        'incrementOrCreate',
        'updateOrCreate',
    ];

    /**
     * Eloquent-only mutations that deliberately disable model events.
     *
     * @var list<string>
     */
    private const array ELOQUENT_QUIET_MUTATIONS = [
        'createQuietly',
        'forceCreateQuietly',
    ];

    /**
     * Require every framework builder API change to be classified.
     */
    public function testFrameworkBuilderPublicSurfaceChangesRequireClassification(): void
    {
        $this->assertSame(
            $this->fixtureMethods(self::QUERY_BUILDER_PUBLIC_METHODS),
            $this->ownPublicMethods(QueryBuilder::class),
            'Query Builder public API changed. Classify every changed method as mutating or non-mutating before updating this fixture.',
        );
        $this->assertSame(
            $this->fixtureMethods(self::ELOQUENT_BUILDER_PUBLIC_METHODS),
            $this->ownPublicMethods(EloquentBuilder::class),
            'Eloquent Builder public API changed. Classify every changed method as mutating or non-mutating before updating this fixture.',
        );
        $this->assertSame(
            $this->fixtureMethods(self::NESTED_SET_QUERY_BUILDER_PUBLIC_METHODS),
            $this->ownPublicMethods(NestedSetQueryBuilder::class),
            'Nested Set Query Builder public API changed. Classify every changed method as mutating or non-mutating before updating this fixture.',
        );
    }

    /**
     * Require every builder mutation to reach an ownership guard or named escape.
     */
    #[Group('tenancy-security-invariant-write-ownership')]
    public function testTenantBuildersClassifyEveryFrameworkMutation(): void
    {
        $queryMethods = $this->fixtureMethods(
            self::QUERY_BUILDER_PUBLIC_METHODS,
        );
        $eloquentMethods = $this->fixtureMethods(
            self::ELOQUENT_BUILDER_PUBLIC_METHODS,
        );

        foreach (self::QUERY_BUILDER_MUTATIONS as $method) {
            $this->assertContains($method, $queryMethods);
        }

        $sharedMutations = array_values(array_intersect(
            self::QUERY_BUILDER_MUTATIONS,
            $eloquentMethods,
        ));
        $queryOnlyMutations = array_values(array_diff(
            self::QUERY_BUILDER_MUTATIONS,
            $eloquentMethods,
        ));

        foreach ($sharedMutations as $method) {
            $this->assertDeclaredBy(TenantEloquentBuilder::class, $method);
            $this->assertDeclaredBy(TenantNestedSetBuilder::class, $method);
            $this->assertDeclaredBy(TenantRootBuilder::class, $method);
        }

        foreach ($queryOnlyMutations as $method) {
            $this->assertDeclaredBy(TenantEloquentBuilder::class, $method);
            $this->assertDeclaredBy(TenantNestedSetBuilder::class, $method);
        }

        $constant = (new ReflectionClass(TenantRootBuilder::class))
            ->getReflectionConstant('FORWARDED_QUERY_MUTATIONS');

        $this->assertNotFalse($constant);

        $forwardedMutations = $constant->getValue();
        $expected = array_fill_keys(array_map(strtolower(...), $queryOnlyMutations), true);
        ksort($forwardedMutations);
        ksort($expected);

        $this->assertSame(
            $expected,
            $forwardedMutations,
            'TenantRootBuilder must forward only Query Builder mutations that Eloquent does not declare itself.',
        );

        $eloquentOnlyMutations = [
            ...self::ELOQUENT_DIRECT_MUTATIONS,
            ...self::ELOQUENT_FUNNEL_MUTATIONS,
            ...self::ELOQUENT_QUIET_MUTATIONS,
        ];

        $this->assertSame(
            count($eloquentOnlyMutations),
            count(array_unique($eloquentOnlyMutations)),
            'An Eloquent-only mutation has more than one classification.',
        );

        foreach ($eloquentOnlyMutations as $method) {
            $this->assertContains($method, $eloquentMethods);
            $this->assertNotContains($method, $queryMethods);
        }

        foreach (self::ELOQUENT_DIRECT_MUTATIONS as $method) {
            $this->assertDeclaredBy(TenantEloquentBuilder::class, $method);
            $this->assertDeclaredBy(TenantNestedSetBuilder::class, $method);
            $this->assertDeclaredBy(TenantRootBuilder::class, $method);
        }

        $nestedSetMethods = $this->fixtureMethods(
            self::NESTED_SET_QUERY_BUILDER_PUBLIC_METHODS,
        );

        foreach ([
            ...self::NESTED_SET_DIRECT_MUTATIONS,
            ...self::NESTED_SET_FUNNEL_MUTATIONS,
        ] as $method) {
            $this->assertContains($method, $nestedSetMethods);
        }

        foreach (self::NESTED_SET_DIRECT_MUTATIONS as $method) {
            $this->assertDeclaredBy(TenantNestedSetBuilder::class, $method);
        }
    }

    /**
     * Return public methods declared by the given class itself.
     *
     * @param class-string $class
     * @return list<string>
     */
    private function ownPublicMethods(string $class): array
    {
        $methods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            array_values(array_filter(
                (new ReflectionClass($class))->getMethods(
                    ReflectionMethod::IS_PUBLIC,
                ),
                static fn (ReflectionMethod $method): bool => $method
                    ->getDeclaringClass()
                    ->getName() === $class,
            )),
        );
        sort($methods);

        return $methods;
    }

    /**
     * Return method names from a compact fixture.
     *
     * @return list<string>
     */
    private function fixtureMethods(string $fixture): array
    {
        $methods = preg_split('/\s+/', trim($fixture));

        if ($methods === false) {
            return [];
        }

        sort($methods);

        return $methods;
    }

    /**
     * Assert a method is declared by the expected guard class.
     *
     * @param class-string $class
     */
    private function assertDeclaredBy(string $class, string $method): void
    {
        $this->assertSame(
            $class,
            (new ReflectionMethod($class, $method))
                ->getDeclaringClass()
                ->getName(),
            "Builder method [{$method}] must be declared by [{$class}] rather than inherited or forwarded.",
        );
    }
}
