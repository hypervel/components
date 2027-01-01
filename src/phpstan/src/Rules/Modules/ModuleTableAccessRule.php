<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Rules\Modules;

use Hypervel\Database\Capsule\Manager as CapsuleManager;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\PHPStan\Properties\ModelPropertyHelper;
use Hypervel\PHPStan\Support\ModuleMap;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Facades\DB;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\DependencyInjection\Conditional;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

use function count;
use function in_array;
use function preg_match;
use function preg_split;
use function sprintf;
use function str_contains;
use function trim;

/**
 * Reports query-builder calls that directly name a table created by another module's migrations.
 *
 * Test files are skipped. Raw SQL, dynamic table names, schema-qualified names, and tables that
 * exist only in a schema dump are not checked.
 *
 * @implements Rule<CallLike>
 *
 * @internal
 */
#[Conditional(attribute: new AutowiredService, if: '%checkModuleTables%')]
class ModuleTableAccessRule implements Rule
{
    /** Methods that name a table on a database connection, database manager, or DB facade. */
    private const array CONNECTION_METHODS = ['table'];

    /** Methods that name a table on a query builder, Eloquent builder, relation, or model. */
    private const array BUILDER_METHODS = [
        'from',
        'join',
        'joinwhere',
        'leftjoin',
        'leftjoinwhere',
        'rightjoin',
        'rightjoinwhere',
        'crossjoin',
        'straightjoin',
        'straightjoinwhere',
    ];

    /**
     * Create a new module table access rule instance.
     */
    public function __construct(
        private ModuleMap $moduleMap,
        private ModelPropertyHelper $modelPropertyHelper,
        private RuntimeInputs $runtimeInputs,
    ) {
    }

    /**
     * Get the node type the rule checks.
     */
    public function getNodeType(): string
    {
        return CallLike::class;
    }

    /**
     * Report direct table access across module boundaries.
     *
     * @param CallLike $node
     * @param DependencyTracker&Scope $scope
     *
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (! $this->isTargetCall($node, $scope)) {
            return [];
        }

        $table = $this->extractTableName($node, $scope);

        if ($table === null) {
            return [];
        }

        $file = $this->moduleMap->fileForScope($scope);

        if ($this->moduleMap->isTestFile($file)) {
            return [];
        }

        if (! $this->moduleMap->hasModules()) {
            $this->runtimeInputs->track($scope);

            return [];
        }

        $this->modelPropertyHelper->trackSchemaDependency($scope);

        $creationFiles = $this->modelPropertyHelper->getTableCreationFiles($table);

        if ($creationFiles === []) {
            return [];
        }

        $owningModule = null;

        foreach ($creationFiles as $creationFile) {
            if ($creationFile === null) {
                return [];
            }

            $module = $this->moduleMap->forFile($creationFile);

            if ($module === null) {
                return [];
            }

            if ($owningModule === null) {
                $owningModule = $module;
            } elseif ($owningModule->name !== $module->name) {
                return [];
            }
        }

        $sourceModule = $this->moduleMap->forFile($file);

        if ($sourceModule?->name === $owningModule->name) {
            return [];
        }

        $message = $sourceModule !== null
            ? sprintf(
                'Module [%s] directly queries table [%s], which belongs to module [%s].',
                $sourceModule->name,
                $table,
                $owningModule->name,
            )
            : sprintf(
                'Code outside module [%s] directly queries its table [%s].',
                $owningModule->name,
                $table,
            );

        return [
            RuleErrorBuilder::message($message)
                ->identifier('hypervel.module.tableAccess')
                ->tip(sprintf(
                    'Access this data through module [%s]\'s public models or API instead.',
                    $owningModule->name,
                ))
                ->build(),
        ];
    }

    /**
     * Determine whether the call targets a table-naming query builder or connection method.
     */
    private function isTargetCall(CallLike $node, Scope $scope): bool
    {
        if ($node->isFirstClassCallable()) {
            return false;
        }

        if ($node instanceof MethodCall) {
            if (! $node->name instanceof Identifier) {
                return false;
            }

            $method = $node->name->toLowerString();
            $isConnectionMethod = in_array($method, self::CONNECTION_METHODS, true);
            $isBuilderMethod = ! $isConnectionMethod && in_array($method, self::BUILDER_METHODS, true);

            if (! $isConnectionMethod && ! $isBuilderMethod) {
                return false;
            }

            $receiverType = $scope->getType($node->var);
            if ($receiverType->isNull()->yes()) {
                return false;
            }

            $receiverType = TypeCombinator::removeNull($receiverType);

            if ($isConnectionMethod) {
                return TypeCombinator::union(
                    new ObjectType(ConnectionInterface::class),
                    new ObjectType(DatabaseManager::class),
                    new ObjectType(CapsuleManager::class),
                )->isSuperTypeOf($receiverType)->yes();
            }

            return TypeCombinator::union(
                new ObjectType(QueryBuilder::class),
                new ObjectType(EloquentBuilder::class),
                new ObjectType(Relation::class),
                new ObjectType(Model::class),
            )->isSuperTypeOf($receiverType)->yes();
        }

        if ($node instanceof StaticCall) {
            if (! $node->name instanceof Identifier) {
                return false;
            }

            $method = $node->name->toLowerString();
            $isConnectionMethod = in_array($method, self::CONNECTION_METHODS, true);
            $isBuilderMethod = ! $isConnectionMethod && in_array($method, self::BUILDER_METHODS, true);

            if (! $isConnectionMethod && ! $isBuilderMethod) {
                return false;
            }

            $classType = $node->class instanceof Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class);

            if ($isConnectionMethod) {
                return TypeCombinator::union(
                    new ObjectType(DB::class),
                    new ObjectType(CapsuleManager::class),
                )->isSuperTypeOf($classType)->yes();
            }

            return (new ObjectType(Model::class))->isSuperTypeOf($classType)->yes();
        }

        return false;
    }

    /**
     * Extract a literal unqualified table name from the call's first argument, stripping any "as" alias.
     */
    private function extractTableName(CallLike $node, Scope $scope): ?string
    {
        $argument = null;

        foreach ($node->getArgs() as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name !== null ? $arg->name->toString() === 'table' : $index === 0) {
                $argument = $arg->value;

                break;
            }
        }

        if ($argument === null) {
            return null;
        }

        $type = $scope->getType($argument);

        if (! $type->isConstantValue()->yes()) {
            return null;
        }

        $strings = $type->getConstantStrings();

        if (count($strings) !== 1) {
            return null;
        }

        $segments = preg_split('/\s+as\s+/i', trim($strings[0]->getValue()));
        $table = $segments !== false ? trim($segments[0]) : '';

        if ($table === '' || str_contains($table, '.') || preg_match('/\s/', $table) === 1) {
            return null;
        }

        return $table;
    }
}
