<?php

declare(strict_types=1);

namespace Hypervel\NestedSet;

use Closure;
use DateTimeInterface;
use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\HasBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Query\Builder as BaseQueryBuilder;
use Hypervel\NestedSet\Eloquent\AncestorsRelation;
use Hypervel\NestedSet\Eloquent\Collection;
use Hypervel\NestedSet\Eloquent\DescendantsRelation;
use Hypervel\NestedSet\Eloquent\QueryBuilder;
use Hypervel\NestedSet\Eloquent\SiblingsRelation;
use Hypervel\Support\Arr;
use LogicException;
use Stringable;

use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_replace;
use function array_slice;
use function array_unique;
use function array_values;
use function ceil;
use function get_debug_type;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_a;
use function is_bool;
use function is_int;
use function is_null;
use function is_string;
use function spl_object_id;
use function sprintf;
use function strlen;
use function ucfirst;

/**
 * @property null|int|string $parent_id
 * @property ?int $depth
 * @property ?static $parent
 */
trait HasNode
{
    /** @use HasBuilder<QueryBuilder<static>> */
    use HasBuilder;

    /**
     * Pending operations.
     *
     * @var array<mixed>
     */
    protected array $pending = [];

    /**
     * Whether the node has moved since last save.
     */
    protected bool $moved = false;

    /**
     * Whether the node is being deleted or restored by an ancestor's evented cascade.
     */
    protected bool $cascadingAsDescendant = false;

    /**
     * Create a new Eloquent query builder for the model.
     *
     * @return QueryBuilder<static>
     */
    public function newEloquentBuilder(BaseQueryBuilder $query): QueryBuilder
    {
        $builderClass = static::$resolvedBuilderClasses[static::class]
            ??= $this->resolveCustomBuilderClass();

        if ($builderClass === false) {
            $builderClass = QueryBuilder::class;
        }

        if (! is_a($builderClass, QueryBuilder::class, true)) {
            throw new LogicException(sprintf(
                'Nested set model [%s] must use a builder that extends [%s].',
                static::class,
                QueryBuilder::class,
            ));
        }

        /** @var QueryBuilder<static> $builder */
        $builder = new $builderClass($query);

        return $builder;
    }

    /**
     * Fire the given event for the model, keeping the tree consistent around its observers.
     *
     * Upstream maintains the tree from listeners registered in bootNodeTrait(). A custom
     * $dispatchesEvents result skips those listeners, and listeners cannot act after every
     * deleting observer has allowed a delete, so the maintenance runs here instead.
     */
    protected function fireModelEvent(string $event, bool $halt = true): mixed
    {
        // Quiet and event-free operations skip tree maintenance, as they skip listeners.
        // Descendants changed by an ancestor's evented cascade only notify observers.
        if (! in_array($event, ['saving', 'deleting', 'deleted', 'restoring', 'restored'], true)
            || ! isset(static::$dispatcher)
            || static::eventsDisabled()
            || ($this->cascadingAsDescendant && $event !== 'saving')
        ) {
            return parent::fireModelEvent($event, $halt);
        }

        switch ($event) {
            case 'saving':
                $this->callPendingAction();
                break;
            case 'deleting':
                $persisted = $this->findPersistedNodeAttributes($this->getMutationIdentityColumns());

                // An ancestor's delete may already have removed the row.
                if ($persisted === null) {
                    return false;
                }

                $this->prepareFromPersistedAttributes($persisted);

                $result = parent::fireModelEvent($event, $halt);

                // Remove descendants once every observer has allowed the delete, and
                // before the node's own row so restricting parent keys are satisfied.
                if ($result !== false && $this->hardDeleting()) {
                    $this->deleteDescendants();
                }

                return $result;
            case 'deleted':
                if ($this->hardDeleting()) {
                    $height = $this->getRgt() - $this->getLft() + 1;

                    $this->newNestedSetQuery()->makeGap($this->getRgt() + 1, -$height);

                    // In case the user wants to re-create the node
                    $this->makeRoot();
                } else {
                    $this->deleteDescendants();
                }

                break;
            case 'restoring':
                $this->prepareForNestedSetMutation([$this->getDeletedAtColumn()]);
                break;
            case 'restored':
                /** @var null|DateTimeInterface|int|string $deletedAt */
                $deletedAt = $this->getPrevious()[$this->getDeletedAtColumn()] ?? null;

                if ($deletedAt !== null) {
                    $this->restoreDescendants($deletedAt);
                }

                break;
        }

        return parent::fireModelEvent($event, $halt);
    }

    /**
     * Set an action.
     */
    protected function setNodeAction(string $action, mixed ...$args): static
    {
        $this->pending = [$action, ...$args];

        return $this;
    }

    /**
     * Call pending action.
     */
    protected function callPendingAction(): void
    {
        $this->moved = false;

        if (! $this->pending && ! $this->exists) {
            $this->makeRoot();
        }

        if (! $this->pending) {
            $this->ensureNestedSetScopeIsUnchanged();

            return;
        }

        $action = $this->pending[0];

        if ($action === 'raw') {
            $this->ensureNestedSetScopeIsUnchanged();
            $this->ensureConcreteNestedSetScope('mutation');
        } else {
            $this->prepareForNestedSetMutation();
        }

        $method = 'action' . ucfirst($action);
        $parameters = array_slice($this->pending, 1);

        $this->pending = [];

        $this->moved = $this->{$method}(...$parameters);
    }

    /**
     * Save the model to the database.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     */
    public function save(array $options = []): bool
    {
        return $this->restorePendingActionUnlessSaved(fn (): bool => parent::save($options));
    }

    /**
     * Save the model to the database, ignoring specific unique constraint conflicts.
     *
     * @param array{touch?: null|bool, ...<string, mixed>} $options
     * @param null|non-empty-array<int, non-empty-string>|non-empty-string $uniqueBy
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): bool
    {
        return $this->restorePendingActionUnlessSaved(fn (): bool => parent::saveOrIgnore($options, $uniqueBy));
    }

    /**
     * Run a save, restoring its consumed action when the save does not complete.
     *
     * @param Closure(): bool $save
     */
    protected function restorePendingActionUnlessSaved(Closure $save): bool
    {
        $pending = $this->pending;
        $saved = false;

        try {
            return $saved = $save();
        } finally {
            // Like dirty attributes, the action survives a save that did not complete,
            // unless an observer queued a new one.
            if (! $saved && $this->pending === []) {
                $this->pending = $pending;
            }
        }
    }

    /**
     * Determine whether the model uses soft deletes.
     */
    public static function usesSoftDelete(): bool
    {
        return static::isSoftDeletable();
    }

    /**
     * Apply a raw node action.
     */
    protected function actionRaw(): bool
    {
        return true;
    }

    /**
     * Resolve the deferred parent and append the node to it.
     */
    protected function actionAppendToParentId(int|string $parentId): bool
    {
        $query = $this->newNestedSetQuery()->useWritePdo();

        if (static::isSoftDeletable()) {
            $query->withoutTrashed();
        }

        $parent = $query->findOrFail($parentId);

        return $this->actionAppendOrPrependPrepared($parent);
    }

    /**
     * Make a root node.
     */
    protected function actionRoot(): bool
    {
        $this->setParent(null)->dirtyBounds();

        // Simplest case that does not affect other nodes.
        if (! $this->exists) {
            $cut = $this->getLowerBound() + 1;

            $this->setLft($cut);
            $this->setRgt($cut + 1);
            $this->setDepth(0);

            return true;
        }

        return $this->insertAt($this->getLowerBound() + 1, 0);
    }

    /**
     * Save the node as a root without moving an existing root.
     */
    protected function actionSaveAsRoot(): bool
    {
        return $this->exists && $this->isRoot()
            ? false
            : $this->actionRoot();
    }

    /**
     * Get the lower bound.
     */
    protected function getLowerBound(): int
    {
        return (int) $this->newNestedSetQuery()
            ->useWritePdo()
            ->max($this->getRgtName());
    }

    /**
     * Append or prepend a node to the parent.
     */
    protected function actionAppendOrPrepend(self $parent, bool $prepend = false): bool
    {
        $parent->prepareForNestedSetMutation();

        return $this->actionAppendOrPrependPrepared($parent, $prepend);
    }

    /**
     * Append or prepend using a parent already read from the write connection.
     */
    protected function actionAppendOrPrependPrepared(self $parent, bool $prepend = false): bool
    {
        $this->assertNodeExists($parent)
            ->assertNotDescendant($parent)
            ->ensureSameTree($parent)
            ->setParent($parent)
            ->dirtyBounds();

        $cut = $prepend ? $parent->getLft() + 1 : $parent->getRgt();
        $parentDepth = $parent->getDepth();
        $targetDepth = $parentDepth === null ? null : $parentDepth + 1;

        if (! $this->insertAt($cut, $targetDepth)) {
            return false;
        }

        $parent->refreshNode();

        return true;
    }

    /**
     * Apply parent model.
     */
    protected function setParent(?Model $value): static
    {
        $this->setParentId($value ? $value->getKey() : null)
            ->setRelation('parent', $value);

        return $this;
    }

    /**
     * Apply the current parent of a sibling without resolving its relation.
     */
    protected function setParentFromSibling(self $node): static
    {
        $parentId = $node->getParentId();

        if ($parentId === null) {
            return $this->setParent(null);
        }

        $this->setParentId($parentId);
        $this->unsetRelation('parent');

        return $this;
    }

    /**
     * Insert node before or after another node.
     */
    protected function actionBeforeOrAfter(self $node, bool $after = false): bool
    {
        $node->prepareForNestedSetMutation();

        $this->assertNodeExists($node)
            ->assertNotDescendant($node)
            ->ensureSameTree($node)
            ->setParentFromSibling($node)
            ->dirtyBounds();

        return $this->insertAt(
            $after ? $node->getRgt() + 1 : $node->getLft(),
            $node->getDepth(),
        );
    }

    /**
     * Refresh node's crucial attributes.
     */
    public function refreshNode(): void
    {
        if (! $this->exists) {
            return;
        }

        $this->applyPersistedNodeAttributes(
            $this->getPersistedNodeAttributes($this->getStructuralColumns()),
        );
    }

    /**
     * Prepare a model to participate in a structural mutation.
     *
     * @param array<int, string> $extraColumns
     */
    public function prepareForNestedSetMutation(array $extraColumns = []): void
    {
        if (! $this->exists) {
            $this->ensureNestedSetScopeIsUnchanged();
            $this->ensureConcreteNestedSetScope('mutation');

            return;
        }

        $columns = array_values(array_unique([
            ...$this->getMutationIdentityColumns(),
            ...$extraColumns,
        ]));

        $this->prepareFromPersistedAttributes($this->getPersistedNodeAttributes($columns));
    }

    /**
     * Prepare an existing model for a structural mutation from its persisted row.
     *
     * @param array<array-key, mixed> $persisted
     */
    protected function prepareFromPersistedAttributes(array $persisted): void
    {
        $this->ensureNestedSetScopeIsUnchanged($persisted);
        $this->applyPersistedNodeAttributes($persisted);
        $this->ensureConcreteNestedSetScope('mutation');
    }

    /**
     * Apply an authoritative structural snapshot to this model.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function applyPersistedNodeAttributes(array $attributes): void
    {
        $this->attributes = array_replace($this->attributes, $attributes);
        $this->syncOriginalAttributes(array_keys($attributes));
        $this->unsetNestedSetRelations();
    }

    /**
     * Read selected attributes from the exact persisted row.
     *
     * @param array<int, string> $columns
     * @return array<array-key, mixed>
     */
    protected function getPersistedNodeAttributes(array $columns): array
    {
        return $this->findPersistedNodeAttributes($columns)
            ?? throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
    }

    /**
     * Read selected attributes from the exact persisted row, if it still exists.
     *
     * @param array<int, string> $columns
     * @return null|array<array-key, mixed>
     */
    protected function findPersistedNodeAttributes(array $columns): ?array
    {
        if (! isset($this->attributes[$this->getKeyName()])) {
            throw new LogicException(sprintf(
                'Nested set model [%s] requires the [%s] column to be selected.',
                static::class,
                $this->getKeyName(),
            ));
        }

        // A base read keeps internal reloads from firing retrieved listeners.
        $attributes = $this->newModelQuery()
            ->useWritePdo()
            ->whereKey($this)
            ->toBase()
            ->first($columns);

        return $attributes === null ? null : (array) $attributes;
    }

    /**
     * Get the columns that define structural position.
     *
     * @return list<string>
     */
    protected function getStructuralColumns(): array
    {
        return [
            $this->getLftName(),
            $this->getRgtName(),
            $this->getDepthName(),
        ];
    }

    /**
     * Get the columns that identify one mutable tree row.
     *
     * @return list<string>
     */
    protected function getMutationIdentityColumns(): array
    {
        return [
            ...$this->getStructuralColumns(),
            $this->getParentIdName(),
            ...$this->getScopeAttributes(),
        ];
    }

    /**
     * Relation to the parent.
     *
     * @return BelongsTo<static, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, $this->getParentIdName())
            ->setModel($this);
    }

    /**
     * Relation to children.
     *
     * @return HasMany<static, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(static::class, $this->getParentIdName())
            ->setModel($this);
    }

    /**
     * Get query for descendants of the node.
     *
     * @return DescendantsRelation<static>
     */
    public function descendants(): DescendantsRelation
    {
        return new DescendantsRelation($this->newQuery(), $this);
    }

    /**
     * Get query for siblings of the node.
     *
     * @return SiblingsRelation<static>
     */
    public function siblings(): SiblingsRelation
    {
        return new SiblingsRelation($this->newQuery(), $this);
    }

    /**
     * Get the relation for the node siblings and the node itself.
     *
     * @return SiblingsRelation<static>
     */
    public function siblingsAndSelf(): SiblingsRelation
    {
        return new SiblingsRelation($this->newQuery(), $this, true);
    }

    /**
     * Get the node siblings and the node itself.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getSiblingsAndSelf(array $columns = ['*']): Collection
    {
        return $this->siblingsAndSelf()->get($columns);
    }

    /**
     * Get query for siblings after the node.
     *
     * @return QueryBuilder<static>
     */
    public function nextSiblings(): QueryBuilder
    {
        $this->ensureParentageLoaded();

        return $this->nextNodes()
            ->where(
                $this->qualifyColumn($this->getParentIdName()),
                '=',
                $this->getParentId(),
            );
    }

    /**
     * Get query for siblings before the node.
     *
     * @return QueryBuilder<static>
     */
    public function prevSiblings(): QueryBuilder
    {
        $this->ensureParentageLoaded();

        return $this->prevNodes()
            ->where(
                $this->qualifyColumn($this->getParentIdName()),
                '=',
                $this->getParentId(),
            );
    }

    /**
     * Get query for nodes after current node.
     *
     * @return QueryBuilder<static>
     */
    public function nextNodes(): QueryBuilder
    {
        $this->ensureBoundsLoaded();
        $this->ensureScopeLoaded();

        return $this->newScopedQuery()
            ->where(
                $this->qualifyColumn($this->getLftName()),
                '>',
                $this->getLft(),
            );
    }

    /**
     * Get query for nodes before current node.
     *
     * @return QueryBuilder<static>
     */
    public function prevNodes(): QueryBuilder
    {
        $this->ensureBoundsLoaded();
        $this->ensureScopeLoaded();

        return $this->newScopedQuery()
            ->where(
                $this->qualifyColumn($this->getLftName()),
                '<',
                $this->getLft(),
            );
    }

    /**
     * Get query ancestors of the node.
     *
     * @return AncestorsRelation<static>
     */
    public function ancestors(): AncestorsRelation
    {
        return new AncestorsRelation($this->newQuery(), $this);
    }

    /**
     * Make this node a root node.
     */
    public function makeRoot(): static
    {
        $this->setParent(null)->dirtyBounds();

        return $this->setNodeAction('root');
    }

    /**
     * Save node as root.
     */
    public function saveAsRoot(): bool
    {
        return $this->setNodeAction('saveAsRoot')->save();
    }

    /**
     * Append and save a node.
     */
    public function appendNode(self $node): bool
    {
        return $node->appendToNode($this)->save();
    }

    /**
     * Prepend and save a node.
     */
    public function prependNode(self $node): bool
    {
        return $node->prependToNode($this)->save();
    }

    /**
     * Append a node to the new parent.
     */
    public function appendToNode(self $parent): static
    {
        return $this->appendOrPrependTo($parent);
    }

    /**
     * Prepend a node to the new parent.
     */
    public function prependToNode(self $parent): static
    {
        return $this->appendOrPrependTo($parent, true);
    }

    /**
     * Prepare the node for insertion as a child.
     */
    public function appendOrPrependTo(self $parent, bool $prepend = false): static
    {
        $this->ensureLoadedStructuralTargetIsValid($parent);

        if (isset($parent->attributes[$parent->getKeyName()])) {
            $this->setParent($parent);
        }

        $this->dirtyBounds();

        return $this->setNodeAction('appendOrPrepend', $parent, $prepend);
    }

    /**
     * Insert self after a node.
     */
    public function afterNode(self $node): static
    {
        return $this->beforeOrAfterNode($node, true);
    }

    /**
     * Insert self before node.
     */
    public function beforeNode(self $node): static
    {
        return $this->beforeOrAfterNode($node);
    }

    /**
     * Prepare the node for insertion beside another node.
     */
    public function beforeOrAfterNode(self $node, bool $after = false): static
    {
        $this->ensureLoadedStructuralTargetIsValid($node);

        if (array_key_exists($node->getParentIdName(), $node->attributes)) {
            $this->setParentFromSibling($node);
        }

        $this->dirtyBounds();

        return $this->setNodeAction('beforeOrAfter', $node, $after);
    }

    /**
     * Insert self after a node and save.
     */
    public function insertAfterNode(self $node): bool
    {
        if (! $this->afterNode($node)->save()) {
            return false;
        }

        $node->refreshNode();

        return true;
    }

    /**
     * Insert self before a node and save.
     */
    public function insertBeforeNode(self $node): bool
    {
        if (! $this->beforeNode($node)->save()) {
            return false;
        }

        // We'll update the target node since it will be moved
        $node->refreshNode();

        return true;
    }

    /**
     * Set raw structural values.
     */
    public function rawNode(
        int $lft,
        int $rgt,
        int|string|null $parentId,
        ?int $depth,
    ): static {
        $this->setLft($lft)
            ->setRgt($rgt)
            ->setParentId($parentId)
            ->setDepth($depth);

        return $this->setNodeAction('raw');
    }

    /**
     * Move node up given amount of positions.
     */
    public function up(int $amount = 1): bool
    {
        if ($amount < 1) {
            return false;
        }

        $this->prepareForNestedSetMutation();

        $sibling = $this->prevSiblings()
            ->useWritePdo()
            ->defaultOrder('desc')
            ->skip($amount - 1)
            ->first();

        if (! $sibling) {
            return false;
        }

        return $this->insertBeforeNode($sibling);
    }

    /**
     * Move node down given amount of positions.
     */
    public function down(int $amount = 1): bool
    {
        if ($amount < 1) {
            return false;
        }

        $this->prepareForNestedSetMutation();

        $sibling = $this->nextSiblings()
            ->useWritePdo()
            ->defaultOrder()
            ->skip($amount - 1)
            ->first();

        if (! $sibling) {
            return false;
        }

        return $this->insertAfterNode($sibling);
    }

    /**
     * Insert node at specific position.
     */
    protected function insertAt(int $position, ?int $targetDepth = null): bool
    {
        return $this->exists
            ? $this->moveNode($position, $targetDepth)
            : $this->insertNode($position, $targetDepth);
    }

    /**
     * Move a node to the new position.
     */
    protected function moveNode(int $position, ?int $targetDepth = null): bool
    {
        $lft = $this->getLft();
        $rgt = $this->getRgt();
        $height = $rgt - $lft + 1;

        $updated = $this->newNestedSetQuery()->moveNode(
            $this->getKey(),
            $position,
            $targetDepth,
            // @phpstan-ignore argument.type (the node's bounds and depth were just reloaded from columns that are not nullable)
            [
                $this->getLftName() => $lft,
                $this->getRgtName() => $rgt,
                $this->getDepthName() => $this->getDepth(),
            ],
        ) > 0;

        if ($updated) {
            // Compute post-move position from pre-move values
            if ($position > $lft) {
                $this->setLft($position - $height);
                $this->setRgt($position - 1);
            } else {
                $this->setLft($position);
                $this->setRgt($position + $height - 1);
            }

            if ($targetDepth !== null) {
                $this->setDepth($targetDepth);
            } else {
                $this->refreshNode();
            }

            // Sync originals: mass UPDATE already set these in DB, avoid redundant Eloquent write
            $this->syncOriginalAttributes([
                $this->getLftName(),
                $this->getRgtName(),
                $this->getDepthName(),
            ]);

            $this->unsetNestedSetRelations();
        }

        return $updated;
    }

    /**
     * Insert new node at specified position.
     */
    protected function insertNode(int $position, ?int $targetDepth = null): bool
    {
        $this->newNestedSetQuery()->makeGap($position, 2);

        $height = $this->getNodeHeight();

        $this->setLft($position);
        $this->setRgt($position + $height - 1);
        $this->setDepth(
            $targetDepth
                ?? $this->newNestedSetQuery()->useWritePdo()->depthForPosition($position),
        );

        return true;
    }

    /**
     * Delete the node's descendants, including any hidden by ordinary global scopes.
     *
     * Hard deletes run before the node's own row is deleted and soft deletes after it,
     * so descendants are never trashed before the node.
     */
    protected function deleteDescendants(): void
    {
        if ($this->shouldFireDescendantEvents()) {
            $this->deleteDescendantsWithEvents(static::isSoftDeletable() && $this->forceDeleting);

            return;
        }

        $query = $this->newNestedSetQuery()->whereDescendantOf($this);

        if ($this->hardDeleting()) {
            // MySQL and MariaDB check a restricting parent key as each row is deleted.
            $query->orderBy($this->getLftName(), 'desc')->forceDelete();
        } else {
            $query->withoutTrashed()->delete();
        }
    }

    /**
     * Determine whether descendant model events should be fired during deletion and restoration.
     */
    protected function shouldFireDescendantEvents(): bool
    {
        return false;
    }

    /**
     * Get the number of descendants loaded per evented deletion or restoration chunk.
     */
    protected function getDescendantChunkSize(): int
    {
        return 1000;
    }

    /**
     * Delete descendants through their model lifecycle in children-first chunks.
     */
    protected function deleteDescendantsWithEvents(bool $forceDelete): void
    {
        $query = $this->newNestedSetQuery()->whereDescendantOf($this);

        if (static::isSoftDeletable() && ! $forceDelete) {
            $query->withoutTrashed();
        }

        $this->changeDescendantsWithEvents(
            $query,
            childrenFirst: true,
            operation: 'Deleting',
            change: static fn (Model $descendant): int|bool|null => $forceDelete
                ? $descendant->forceDelete()
                : $descendant->delete(),
        );
    }

    /**
     * Change descendants one at a time in bounded chunks ordered by their left bound.
     *
     * @param QueryBuilder<static> $query
     * @param Closure(static): (null|bool|int) $change
     */
    protected function changeDescendantsWithEvents(
        QueryBuilder $query,
        bool $childrenFirst,
        string $operation,
        Closure $change,
    ): void {
        $lftName = $this->getLftName();
        $chunkSize = $this->getDescendantChunkSize();
        $cursor = null;

        $query->useWritePdo()->orderBy($lftName, $childrenFirst ? 'desc' : 'asc');

        do {
            $chunk = clone $query;

            if ($cursor !== null) {
                $chunk->where($lftName, $childrenFirst ? '<' : '>', $cursor);
            }

            $descendants = $chunk->limit($chunkSize)->get();

            foreach ($descendants as $descendant) {
                $cursor = $descendant->getLft();
                $descendant->cascadingAsDescendant = true;

                try {
                    if ($change($descendant) === false) {
                        throw new LogicException(sprintf(
                            '%s nested set descendant [%s] with key [%s] was vetoed.',
                            $operation,
                            $descendant::class,
                            $descendant->getKey() ?? 'null',
                        ));
                    }
                } finally {
                    $descendant->cascadingAsDescendant = false;
                }
            }
        } while ($descendants->count() === $chunkSize);
    }

    /**
     * Restore descendants deleted at or after the given stored deletion time.
     */
    protected function restoreDescendants(DateTimeInterface|int|string $deletedAt): void
    {
        $query = $this->newNestedSetQuery()
            ->whereDescendantOf($this)
            ->where($this->getDeletedAtColumn(), '>=', $deletedAt);

        if ($this->shouldFireDescendantEvents()) {
            $this->changeDescendantsWithEvents(
                $query,
                childrenFirst: false,
                operation: 'Restoring',
                change: static fn (Model $descendant): bool => $descendant->restore(),
            );

            return;
        }

        $query->restore();
    }

    /**
     * Get a new base query that includes deleted nodes.
     *
     * @return QueryBuilder<static>
     */
    public function newNestedSetQuery(?string $table = null): QueryBuilder
    {
        $builder = $this->newQuery()->withoutGlobalScopes();

        return $this->applyNestedSetScope($builder, $table);
    }

    /**
     * Get a new query with ordinary visibility and the concrete tree scope.
     *
     * @return QueryBuilder<static>
     */
    public function newScopedQuery(?string $table = null): QueryBuilder
    {
        return $this->applyNestedSetScope($this->newQuery(), $table);
    }

    /**
     * Apply the concrete tree scope to the query.
     *
     * @template TQuery of BaseQueryBuilder|EloquentBuilder<*>
     *
     * @param TQuery $query
     * @return TQuery
     */
    public function applyNestedSetScope(
        BaseQueryBuilder|EloquentBuilder $query,
        ?string $table = null,
    ): BaseQueryBuilder|EloquentBuilder {
        $scope = $this->getNestedSetScope();

        if ($scope === []) {
            return $query;
        }

        if ($table === null || $table === '') {
            $table = $query instanceof EloquentBuilder
                ? $query->getSourceName()
                : ($query->getFromAlias() ?? $this->getTable());
        }

        foreach ($scope as $attribute => $value) {
            $query->where(
                $table . '.' . $attribute,
                '=',
                $value,
            );
        }

        return $query;
    }

    /**
     * Get the attributes that partition nested set trees.
     *
     * @return array<int, string>
     */
    protected function getScopeAttributes(): array
    {
        return [];
    }

    /**
     * Get the names of the attributes that partition nested set trees.
     *
     * @internal
     * @return array<int, string>
     */
    public function getNestedSetScopeAttributes(): array
    {
        return $this->getScopeAttributes();
    }

    /**
     * Determine whether every configured scope attribute is loaded.
     */
    public function hasCompleteNestedSetScope(): bool
    {
        foreach ($this->getScopeAttributes() as $attribute) {
            if (! array_key_exists($attribute, $this->attributes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ensure an existing model has not changed tree scope.
     *
     * @param null|array<array-key, mixed> $persisted
     */
    protected function ensureNestedSetScopeIsUnchanged(?array $persisted = null): void
    {
        $scopeAttributes = $this->getScopeAttributes();

        if (! $this->exists || $scopeAttributes === []) {
            return;
        }

        $missingOriginals = [];

        foreach ($scopeAttributes as $attribute) {
            if (! array_key_exists($attribute, $this->original)) {
                $missingOriginals[] = $attribute;
            }
        }

        if ($missingOriginals !== []) {
            $persisted ??= $this->getPersistedNodeAttributes($this->getMutationIdentityColumns());

            foreach ($persisted as $attribute => $value) {
                if (! array_key_exists($attribute, $this->attributes)) {
                    $this->attributes[$attribute] = $value;
                }

                if (! array_key_exists($attribute, $this->original)) {
                    $this->original[$attribute] = $value;
                }
            }
        }

        foreach ($scopeAttributes as $attribute) {
            if ($this->isDirty($attribute)) {
                throw new LogicException(sprintf(
                    'Nested set scope attribute [%s] cannot be changed on an existing [%s] model.',
                    $attribute,
                    static::class,
                ));
            }
        }
    }

    /**
     * Ensure a model selects one concrete nested set scope.
     */
    protected function ensureConcreteNestedSetScope(string $operation): void
    {
        foreach ($this->getScopeAttributes() as $attribute) {
            if (! array_key_exists($attribute, $this->attributes)) {
                throw new LogicException(sprintf(
                    'Nested set %s for [%s] requires a concrete scoped([...]) selection because attribute [%s] was not selected.',
                    $operation,
                    static::class,
                    $attribute,
                ));
            }
        }
    }

    /**
     * Get the normalized scope values for this tree.
     *
     * @return array<string, null|int|string>
     */
    public function getNestedSetScope(): array
    {
        $scope = [];

        foreach ($this->getScopeAttributes() as $attribute) {
            $scope[$attribute] = $this->normalizeNestedSetScopeValue(
                $attribute,
                $this->getAttributeValue($attribute),
            );
        }

        return $scope;
    }

    /**
     * Normalize a nested set scope value for SQL and identity comparisons.
     */
    protected function normalizeNestedSetScopeValue(string $attribute, mixed $value): int|string|null
    {
        $value = enum_value($value);

        return match (true) {
            $value === null, is_int($value), is_string($value) => $value,
            is_bool($value) => (int) $value,
            $value instanceof DateTimeInterface => $value->format($this->getDateFormat()),
            $value instanceof Stringable => (string) $value,
            default => throw new LogicException(sprintf(
                'Nested set model [%s] has unsupported scope value [%s] for attribute [%s].',
                static::class,
                get_debug_type($value),
                $attribute,
            )),
        };
    }

    /**
     * Get the stable identity key for this tree scope.
     */
    public function getNestedSetScopeKey(): string
    {
        if ((! $this->exists || $this->wasRecentlyCreated) && ! $this->hasCompleteNestedSetScope()) {
            return 'incomplete:' . spl_object_id($this);
        }

        $key = '';

        foreach ($this->getNestedSetScope() as $value) {
            $key .= $value === null
                ? '-1:'
                : strlen((string) $value) . ':' . $value;
        }

        return $key;
    }

    /**
     * Begin a query for one concrete nested set scope.
     *
     * @param array<array-key, mixed> $attributes
     * @return QueryBuilder<static>
     */
    public static function scoped(array $attributes): QueryBuilder
    {
        $instance = new static;

        $instance->setRawAttributes($attributes);

        return $instance->newScopedQuery();
    }

    /**
     * Create a new nested set collection.
     *
     * @param array<array-key, Model> $models
     * @return Collection<array-key, static>
     */
    public function newCollection(array $models = []): Collection
    {
        /** @var Collection<array-key, static> $collection */
        $collection = new Collection($models);

        if (Model::isAutomaticallyEagerLoadingRelationships()) {
            $collection->withRelationshipAutoloading();
        }

        return $collection;
    }

    /**
     * Use `children` key on `$attributes` to create child nodes.
     *
     * @param array<array-key, mixed> $attributes
     */
    public static function create(array $attributes = [], ?self $parent = null): static
    {
        $children = Arr::pull($attributes, 'children');

        $instance = new static($attributes);

        if ($parent) {
            $instance->appendToNode($parent);
        }

        $instance->save();

        $relation = $instance->newCollection();

        foreach ((array) $children as $child) {
            $relation->add(static::create($child, $instance));
        }

        // Each append refreshes this node, but descendants of the last child widen it afterwards.
        if ($relation->isNotEmpty()) {
            $instance->refreshNode();
        }

        $relationParent = clone $instance;
        $relationParent->setRelations([]);

        foreach ($relation as $child) {
            $child->setRelation('parent', $relationParent);
        }

        return $instance->setRelation('children', $relation);
    }

    /**
     * Get node height (rgt - lft + 1).
     */
    public function getNodeHeight(): int
    {
        if (! $this->exists) {
            return 2;
        }

        $this->ensureBoundsLoaded();

        return $this->getRgt() - $this->getLft() + 1;
    }

    /**
     * Get number of descendant nodes.
     */
    public function getDescendantCount(): int
    {
        return (int) ceil($this->getNodeHeight() / 2) - 1;
    }

    /**
     * Set the value of model's parent id key.
     * Behind the scenes node is appended to found parent node.
     */
    public function setParentIdAttribute(int|string|null $value): static
    {
        $parentIdName = $this->getParentIdName();

        if (array_key_exists($parentIdName, $this->attributes)) {
            $current = $this->getParentId();

            if ($current === $value || ($current !== null && $value !== null && (string) $current === (string) $value)) {
                return $this;
            }
        }

        if ($value === null) {
            return $this->makeRoot();
        }

        // The new parent is only looked up when the save runs, so forget a loaded old one.
        $this->unsetRelation('parent');

        return $this->setParentId($value)->setNodeAction('appendToParentId', $value);
    }

    /**
     * Get whether node is root.
     */
    public function isRoot(): bool
    {
        return $this->getParentId() === null && array_key_exists($this->getParentIdName(), $this->attributes);
    }

    /**
     * Determine whether the node is a leaf.
     */
    public function isLeaf(): bool
    {
        $lft = $this->getLft();
        $rgt = $this->getRgt();

        return $lft !== null && $rgt !== null && $lft + 1 === $rgt;
    }

    /**
     * Get the lft key name.
     */
    public function getLftName(): string
    {
        return NestedSet::LFT;
    }

    /**
     * Get the rgt key name.
     */
    public function getRgtName(): string
    {
        return NestedSet::RGT;
    }

    /**
     * Get the parent id key name.
     */
    public function getParentIdName(): string
    {
        return NestedSet::PARENT_ID;
    }

    /**
     * Get the depth column name.
     */
    public function getDepthName(): string
    {
        return NestedSet::DEPTH;
    }

    /**
     * Get the value of the model's lft key.
     */
    public function getLft(): ?int
    {
        $value = $this->getAttributeValue($this->getLftName());

        return is_null($value) ? null : (int) $value;
    }

    /**
     * Get the value of the model's rgt key.
     */
    public function getRgt(): ?int
    {
        $value = $this->getAttributeValue($this->getRgtName());

        return is_null($value) ? null : (int) $value;
    }

    /**
     * Get the value of the model's parent id key.
     */
    public function getParentId(): int|string|null
    {
        return $this->getAttributeValue($this->getParentIdName());
    }

    /**
     * Get the node depth.
     */
    public function getDepth(): ?int
    {
        $value = $this->getAttributeValue($this->getDepthName());

        return $value === null ? null : (int) $value;
    }

    /**
     * Return the node that is next to the current node without constraining to siblings.
     * This can be either a next sibling or a next sibling of the parent node.
     *
     * @param array<int, Expression|string> $columns
     * @return null|static
     */
    public function getNextNode(array $columns = ['*']): ?Model
    {
        return $this->nextNodes()->defaultOrder()->first($columns);
    }

    /**
     * Return the node that is before the current node without constraining to siblings.
     * This can be either a prev sibling or parent node.
     *
     * @param array<int, Expression|string> $columns
     * @return null|static
     */
    public function getPrevNode(array $columns = ['*']): ?Model
    {
        return $this->prevNodes()->defaultOrder('desc')->first($columns);
    }

    /**
     * Get the node's ancestors.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getAncestors(array $columns = ['*']): Collection
    {
        return $this->ancestors()->get($columns);
    }

    /**
     * Get the node's descendants.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getDescendants(array $columns = ['*']): Collection
    {
        return $this->descendants()->get($columns);
    }

    /**
     * Get the node's siblings.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getSiblings(array $columns = ['*']): Collection
    {
        return $this->siblings()->get($columns);
    }

    /**
     * Get siblings after the node.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getNextSiblings(array $columns = ['*']): Collection
    {
        return $this->nextSiblings()->get($columns);
    }

    /**
     * Get siblings before the node.
     *
     * @param array<int, Expression|string> $columns
     * @return Collection<int, static>
     */
    public function getPrevSiblings(array $columns = ['*']): Collection
    {
        return $this->prevSiblings()->get($columns);
    }

    /**
     * Get the next sibling.
     *
     * @param array<int, Expression|string> $columns
     * @return null|static
     */
    public function getNextSibling(array $columns = ['*']): ?Model
    {
        return $this->nextSiblings()->defaultOrder()->first($columns);
    }

    /**
     * Get the previous sibling.
     *
     * @param array<int, Expression|string> $columns
     * @return null|static
     */
    public function getPrevSibling(array $columns = ['*']): ?Model
    {
        return $this->prevSiblings()->defaultOrder('desc')->first($columns);
    }

    /**
     * Get whether a node is a descendant of other node.
     */
    public function isDescendantOf(self $other): bool
    {
        return $this->exists
            && $other->exists
            && $this->isSameTree($other)
            && ! $this->isSameNode($other)
            && $this->isInsideBoundsOf($other);
    }

    /**
     * Determine whether this node is the other node or one of its descendants.
     */
    public function isSelfOrDescendantOf(self $other): bool
    {
        return $this->exists
            && $other->exists
            && $this->isSameTree($other)
            && ($this->isSameNode($other) || $this->isInsideBoundsOf($other));
    }

    /**
     * Determine whether this node's left bound lies inside the other node's bounds.
     */
    protected function isInsideBoundsOf(self $other): bool
    {
        $lft = $this->getLft();
        $otherLft = $other->getLft();
        $otherRgt = $other->getRgt();

        return $lft !== null && $otherLft !== null && $otherRgt !== null && $lft > $otherLft && $lft < $otherRgt;
    }

    /**
     * Get whether the node is immediate children of other node.
     */
    public function isChildOf(self $other): bool
    {
        $parentId = $this->getParentId();
        $otherKey = $other->getKey();

        return $this->exists
            && $other->exists
            && $parentId !== null
            && $otherKey !== null
            && $this->isSameTree($other)
            && (string) $parentId === (string) $otherKey;
    }

    /**
     * Get whether the node is a sibling of another node.
     */
    public function isSiblingOf(self $other): bool
    {
        if (! $this->exists
            || ! $other->exists
            || ! $this->isSameTree($other)
            || $this->isSameNode($other)
        ) {
            return false;
        }

        $parentId = $this->getParentId();
        $otherParentId = $other->getParentId();

        return $parentId === null || $otherParentId === null
            ? $parentId === $otherParentId
            : (string) $parentId === (string) $otherParentId;
    }

    /**
     * Get whether the node is an ancestor of other node, including immediate parent.
     */
    public function isAncestorOf(self $other): bool
    {
        return $other->isDescendantOf($this);
    }

    /**
     * Get whether the node is itself or an ancestor of other node, including immediate parent.
     */
    public function isSelfOrAncestorOf(self $other): bool
    {
        return $other->isSelfOrDescendantOf($this);
    }

    /**
     * Get whether the node has moved since last save.
     */
    public function hasMoved(): bool
    {
        return $this->moved;
    }

    /**
     * Get whether user is intended to delete the model from database entirely.
     */
    protected function hardDeleting(): bool
    {
        return ! static::isSoftDeletable() || $this->forceDeleting;
    }

    /**
     * Get the node bounds.
     *
     * @return array{?int, ?int}
     */
    public function getBounds(): array
    {
        return [$this->getLft(), $this->getRgt()];
    }

    /**
     * Set the left bound.
     */
    public function setLft(?int $value): static
    {
        $this->attributes[$this->getLftName()] = $value;

        return $this;
    }

    /**
     * Set the right bound.
     */
    public function setRgt(?int $value): static
    {
        $this->attributes[$this->getRgtName()] = $value;

        return $this;
    }

    /**
     * Set the parent key.
     */
    public function setParentId(int|string|null $value): static
    {
        // Only null marks a root; unlike upstream, 0 and '' stay real parent keys.
        $this->attributes[$this->getParentIdName()] = $value;

        return $this;
    }

    /**
     * Set the node depth.
     */
    public function setDepth(?int $value): static
    {
        $this->attributes[$this->getDepthName()] = $value ?? 0;

        return $this;
    }

    /**
     * Mark the stored bounds as dirty.
     */
    protected function dirtyBounds(): static
    {
        $this->original[$this->getLftName()] = null;
        $this->original[$this->getRgtName()] = null;

        return $this;
    }

    /**
     * Forget relations derived from the node's structural position.
     */
    protected function unsetNestedSetRelations(): void
    {
        foreach ([
            'parent',
            'children',
            'ancestors',
            'descendants',
            'siblings',
            'siblingsAndSelf',
        ] as $relation) {
            $this->unsetRelation($relation);
        }
    }

    /**
     * Reject structural targets that are already known to be unusable.
     *
     * Partial models are deliberately allowed here. The save boundary reloads
     * every participant from the write connection before changing the tree.
     */
    protected function ensureLoadedStructuralTargetIsValid(self $node): void
    {
        if (NestedSet::structuralIdentity($this) !== NestedSet::structuralIdentity($node)) {
            throw new LogicException('Nodes must be in the same tree.');
        }

        foreach ([$node->getLftName(), $node->getRgtName()] as $column) {
            if (array_key_exists($column, $node->attributes)
                && (int) $node->attributes[$column] < 1
            ) {
                throw new LogicException('Node must be part of a tree.');
            }
        }

        if ($this->hasCompleteNestedSetScope()
            && $node->hasCompleteNestedSetScope()
            && ! $this->isSameScope($node)
        ) {
            throw new LogicException('Nodes must be in the same tree.');
        }

        $this->assertNotDescendant($node);
    }

    /**
     * Assert that a node is neither this node nor one of its descendants.
     */
    protected function assertNotDescendant(self $node): static
    {
        // Saving reloads partial nodes from the write connection before checking them again.
        if ($node === $this
            || $this->isSameNode($node)
            || ($this->hasLoadedBounds()
                && $node->hasLoadedBounds()
                && $this->hasCompleteNestedSetScope()
                && $node->hasCompleteNestedSetScope()
                && $node->isDescendantOf($this))) {
            throw new LogicException('Node must not be a descendant.');
        }

        return $this;
    }

    /**
     * Assert that a node has positive tree bounds.
     *
     * @phpstan-assert !null $node->getLft()
     * @phpstan-assert !null $node->getRgt()
     */
    protected function assertNodeExists(self $node): static
    {
        if (($node->getLft() ?? 0) < 1 || ($node->getRgt() ?? 0) < 1) {
            throw new LogicException('Node must be part of a tree.');
        }

        return $this;
    }

    /**
     * Determine whether both bounds are available.
     */
    protected function hasLoadedBounds(): bool
    {
        return isset($this->attributes[$this->getLftName()], $this->attributes[$this->getRgtName()]);
    }

    /**
     * Ensure that this node has loaded bounds.
     *
     * @internal
     */
    public function ensureBoundsLoaded(): void
    {
        if (! $this->hasLoadedBounds()) {
            throw new LogicException(sprintf(
                'Nested set node [%s] must have loaded bounds.',
                static::class,
            ));
        }
    }

    /**
     * Ensure that this node has loaded parentage.
     */
    protected function ensureParentageLoaded(): void
    {
        if (! array_key_exists($this->getParentIdName(), $this->attributes)) {
            throw new LogicException(sprintf(
                'Nested set node [%s] must have a loaded parent.',
                static::class,
            ));
        }
    }

    /**
     * Ensure that this node has loaded scope attributes.
     *
     * @internal
     */
    public function ensureScopeLoaded(): void
    {
        foreach ($this->getScopeAttributes() as $attribute) {
            if (! array_key_exists($attribute, $this->attributes)) {
                throw new LogicException(sprintf(
                    'Nested set node [%s] must have scope attribute [%s] selected.',
                    static::class,
                    $attribute,
                ));
            }
        }
    }

    /**
     * Ensure that a node belongs to the same nested set tree.
     */
    protected function ensureSameTree(self $node): static
    {
        if (! $this->isSameTree($node)) {
            throw new LogicException('Nodes must be in the same tree.');
        }

        return $this;
    }

    /**
     * Determine whether a node belongs to the same concrete scope.
     */
    protected function isSameScope(self $node): bool
    {
        return $this->getNestedSetScopeKey() === $node->getNestedSetScopeKey();
    }

    /**
     * Determine whether the models address the same nested set tree.
     */
    protected function isSameTree(self $node): bool
    {
        return NestedSet::structuralIdentity($this) === NestedSet::structuralIdentity($node)
            && $this->isSameScope($node);
    }

    /**
     * Determine whether the models address the same persisted row.
     */
    protected function isSameNode(self $node): bool
    {
        if (! isset($this->attributes[$this->getKeyName()], $node->attributes[$node->getKeyName()])) {
            return false;
        }

        if ($this->is($node)) {
            return true;
        }

        return (string) $this->getKey() === (string) $node->getKey()
            && NestedSet::structuralIdentity($this) === NestedSet::structuralIdentity($node);
    }

    /**
     * Clone the node without structural attributes.
     *
     * @param null|array<int, string> $except
     */
    public function replicate(?array $except = null): static
    {
        $defaults = [
            $this->getParentIdName(),
            $this->getLftName(),
            $this->getRgtName(),
            $this->getDepthName(),
        ];

        $except = $except ? array_unique(array_merge($except, $defaults)) : $defaults;

        return parent::replicate($except);
    }
}
