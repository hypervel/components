<?php

declare(strict_types=1);

namespace Hypervel\Types\Relations;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasManyThrough;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\HasOneThrough;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphOne;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\MorphToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Pagination\Cursor;
use PDO;

use function PHPStan\Testing\assertType;

function test(User $user, Post $post, Comment $comment, ChildUser $child): void
{
    assertType('Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Address, Hypervel\Types\Relations\User>', $user->address());
    assertType('Hypervel\Types\Relations\Address|null', $user->address()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Address>', $user->address()->get());
    assertType('Hypervel\Types\Relations\Address', $user->address()->make());
    assertType('Hypervel\Types\Relations\Address', $user->address()->create());
    assertType('Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Address, Hypervel\Types\Relations\ChildUser>', $child->address());
    assertType('Hypervel\Types\Relations\Address', $child->address()->make());
    assertType('Hypervel\Types\Relations\Address', $child->address()->create([]));
    assertType('Hypervel\Types\Relations\Address', $child->address()->getRelated());
    assertType('Hypervel\Types\Relations\ChildUser', $child->address()->getParent());
    assertType('Hypervel\Database\Eloquent\Builder<*>|null', $user->address()->getOneOfManySubQuery());
    $user->address()->ofMany(['id' => 'max'], function ($query) {
        assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
    });

    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->posts());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->fetchUsing(PDO::FETCH_ASSOC)->get());
    assertType('Hypervel\Types\Relations\Post|null', $user->posts()->useWritePdo()->first());
    assertType('Hypervel\Database\Query\Builder', $user->posts()->dump());
    assertType('stdClass|null', $user->posts()->dumpRawSql()->first());
    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->posts()->clone());
    // applyScopes() returns the same builder when there are no scopes, which the relation returns as itself.
    assertType('Hypervel\Database\Eloquent\Builder<Hypervel\Types\Relations\Post>|Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->posts()->applyScopes());
    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->posts()->whereIn('id', [1]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->whereIn('id', [1])->get());
    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->posts()->whereCan('edit'));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->makeMany([['title' => 'Hello']]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->createMany([['title' => 'Hello']]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->createManyQuietly([['title' => 'Hello']]));
    assertType('Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->latestPost());
    assertType('Hypervel\Types\Relations\Post', $user->posts()->make());
    assertType('Hypervel\Types\Relations\Post', $user->posts()->findOrNew($post));
    assertType('Hypervel\Types\Relations\Post', $user->posts()->create());
    assertType('Hypervel\Types\Relations\Post', $user->posts()->save(new Post));
    assertType('Hypervel\Types\Relations\Post', $user->posts()->saveQuietly(new Post));
    $posts = $user->posts()->getResults();
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Post>', $user->posts()->saveMany($posts));
    assertType('array<int, Hypervel\Types\Relations\Post>', $user->posts()->saveManyQuietly($posts->all()));

    assertType("Hypervel\\Database\\Eloquent\\Relations\\BelongsToMany<Hypervel\\Types\\Relations\\Role, Hypervel\\Types\\Relations\\User, Hypervel\\Database\\Eloquent\\Relations\\Pivot, 'pivot'>", $user->roles());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->get());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->whereIn('id', [1])->get());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->find([1]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->findMany([1, 2, 3]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->findOrNew([1]));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->findOrFail([1]));
    assertType('42|Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->findOr([1], fn () => 42));
    assertType('42|Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->findOr([1], callback: fn () => 42));
    assertType('Hypervel\Types\Relations\Role', $user->roles()->findOrNew(1));
    assertType('Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}', $user->roles()->findOrFail(1));
    assertType('(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})|null', $user->roles()->find(1));
    assertType('(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})|null', $user->roles()->find(new Role));
    assertType('Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}', $user->roles()->findOrFail(new Role));
    assertType('Hypervel\Types\Relations\Role', $user->roles()->findOrNew(new Role));
    assertType('42|(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})', $user->roles()->findOr(new Role, fn (): int => 42));
    assertType('42|(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})', $user->roles()->findOr(1, fn () => 42));
    assertType('42|(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})', $user->roles()->findOr(1, callback: fn () => 42));
    assertType('(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})|null', $user->roles()->first());
    assertType('42|(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})', $user->roles()->firstOr(fn () => 42));
    assertType('42|(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})', $user->roles()->firstOr(callback: fn () => 42));
    assertType('(Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot})|null', $user->roles()->firstWhere('foo'));
    assertType('Hypervel\Types\Relations\Role', $user->roles()->firstOrNew());
    assertType('Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}', $user->roles()->firstOrFail());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->firstOrCreate());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->create());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->createQuietly());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->forceCreate());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->forceCreateQuietly());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->createOrFirst());
    assertType('Hypervel\Types\Relations\Role', $user->roles()->updateOrCreate([]));
    assertType('Hypervel\Types\Relations\Role', $user->roles()->save(new Role));
    assertType('Hypervel\Types\Relations\Role', $user->roles()->saveQuietly(new Role));
    $roles = $user->roles()->getResults();
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->saveMany($roles));
    assertType('array<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->saveMany($roles->all()));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->saveManyQuietly($roles));
    assertType('array<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->saveManyQuietly($roles->all()));
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->saveMany($roles->lazy()));
    assertType('array<int, Hypervel\Types\Relations\Role>', $user->roles()->createMany([['name' => 'Admin']]));
    assertType('array<int, Hypervel\Types\Relations\Role>', $user->roles()->createManyQuietly([['name' => 'Admin']]));
    assertType('array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}', $user->roles()->sync($roles));
    assertType('array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}', $user->roles()->syncWithoutDetaching($roles));
    assertType('array{attached: array<int, mixed>, detached: array<int, mixed>, updated: array<int, mixed>}', $user->roles()->syncWithPivotValues($roles, []));
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->lazy());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->lazyById());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $user->roles()->cursor());
    assertType('Hypervel\Pagination\LengthAwarePaginator<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>>', $user->roles()->paginate());
    assertType('Hypervel\Pagination\Paginator<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>>', $user->roles()->simplePaginate());
    assertType('Hypervel\Pagination\CursorPaginator<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>>', $user->roles()->cursorPaginate(cursor: new Cursor(['id' => 1])));
    $user->roles()->chunk(1, function ($roles, $page) {
        assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}>', $roles);
        assertType('int', $page);
    });
    $user->roles()->lazy()->each(function ($role, $key): void {
        assertType('Hypervel\Types\Relations\Role&object{pivot: Hypervel\Database\Eloquent\Relations\Pivot}', $role);
        assertType('int', $key);
    });

    assertType("Hypervel\\Database\\Eloquent\\Relations\\BelongsToMany<Hypervel\\Types\\Relations\\Role, Hypervel\\Types\\Relations\\User, Hypervel\\Types\\Relations\\Tenant, 'pivot'>", $user->tenantRoles());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Types\Relations\Tenant}>', $user->tenantRoles()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{pivot: Hypervel\Types\Relations\Tenant}>', $user->tenantRoles()->get());

    assertType('Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Car, Hypervel\Types\Relations\Mechanic, Hypervel\Types\Relations\User>', $user->car());
    assertType('Hypervel\Types\Relations\Car|null', $user->car()->getResults());
    assertType('Hypervel\Types\Relations\Mechanic', $user->car()->getParent());
    assertType("array<'owner', Hypervel\\Types\\Relations\\User>", $user->car()->initRelation(['owner' => $user], 'car'));
    $user->car()->withDefault(function ($car, $owner): void {
        assertType('Hypervel\Types\Relations\Car', $car);
        assertType('Hypervel\Types\Relations\User', $owner);
    });
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Car>', $user->car()->find([1]));
    assertType('42|Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Car>', $user->car()->findOr([1], fn () => 42));
    assertType('42|Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Car>', $user->car()->findOr([1], callback: fn () => 42));
    assertType('Hypervel\Types\Relations\Car|null', $user->car()->find(1));
    assertType('Hypervel\Types\Relations\Car|null', $user->car()->find(new Car));
    assertType('Hypervel\Types\Relations\Car', $user->car()->findOrFail(new Car));
    assertType('42|Hypervel\Types\Relations\Car', $user->car()->findOr(new Car, fn (): int => 42));
    assertType('42|Hypervel\Types\Relations\Car', $user->car()->findOr(1, fn () => 42));
    assertType('42|Hypervel\Types\Relations\Car', $user->car()->findOr(1, callback: fn () => 42));
    assertType('Hypervel\Types\Relations\Car|null', $user->car()->first());
    assertType('42|Hypervel\Types\Relations\Car', $user->car()->firstOr(fn () => 42));
    assertType('42|Hypervel\Types\Relations\Car', $user->car()->firstOr(callback: fn () => 42));
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Car>', $user->car()->lazy());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Car>', $user->car()->lazyById());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Car>', $user->car()->cursor());

    assertType('Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, Hypervel\Types\Relations\User>', $user->parts());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Part>', $user->parts()->getResults());
    assertType('Hypervel\Pagination\LengthAwarePaginator<int, Hypervel\Types\Relations\Part, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Part>>', $user->parts()->paginate());
    assertType('Hypervel\Pagination\Paginator<int, Hypervel\Types\Relations\Part, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Part>>', $user->parts()->simplePaginate());
    assertType('Hypervel\Pagination\CursorPaginator<int, Hypervel\Types\Relations\Part, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Part>>', $user->parts()->cursorPaginate(cursor: new Cursor(['id' => 1])));
    // The parent query of a through relation's existence query is the declaring model's, not the intermediate's.
    assertType('Hypervel\Database\Eloquent\Builder<Hypervel\Types\Relations\Part>', $user->parts()->getRelationExistenceQuery(Part::query(), User::query()));
    assertType('Hypervel\Database\Eloquent\Builder<Hypervel\Types\Relations\Part>', $user->parts()->getRelationExistenceCountQuery(Part::query(), User::query()));

    assertType('Hypervel\Database\Eloquent\Builder<Hypervel\Types\Relations\User>', $user->resolveRouteBindingQuery($user, 1));
    assertType('Hypervel\Database\Eloquent\Builder<Hypervel\Types\Relations\Post>', $user->resolveRouteBindingQuery($post, 1));
    assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, Hypervel\Types\Relations\User>', $user->resolveRouteBindingQuery($user->posts(), 1));
    $user->parts()->chunk(1, function ($parts, $page) {
        assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Part>', $parts);
        assertType('int', $page);
    });
    $user->parts()->lazy()->each(function ($part, $key): void {
        assertType('Hypervel\Types\Relations\Part', $part);
        assertType('int', $key);
    });
    assertType('Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, Hypervel\Types\Relations\User>', $user->firstPart());

    assertType('Hypervel\Database\Eloquent\Relations\BelongsTo<Hypervel\Types\Relations\User, Hypervel\Types\Relations\Post>', $post->user());
    assertType('Hypervel\Types\Relations\User|null', $post->user()->getResults());
    assertType('Hypervel\Types\Relations\User', $post->user()->make());
    assertType('Hypervel\Types\Relations\User', $post->user()->create());
    assertType('Hypervel\Types\Relations\Post', $post->user()->associate(new User));
    assertType('Hypervel\Types\Relations\Post', $post->user()->dissociate());
    assertType('Hypervel\Types\Relations\Post', $post->user()->disassociate());
    assertType('Hypervel\Types\Relations\Post', $post->user()->getChild());

    assertType('Hypervel\Database\Eloquent\Relations\MorphOne<Hypervel\Types\Relations\Image, Hypervel\Types\Relations\Post>', $post->image());
    assertType('Hypervel\Types\Relations\Image|null', $post->image()->getResults());
    assertType('Hypervel\Types\Relations\Image', $post->image()->forceCreate([]));

    assertType('Hypervel\Database\Eloquent\Relations\MorphMany<Hypervel\Types\Relations\Comment, Hypervel\Types\Relations\Post>', $post->comments());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Comment>', $post->comments()->getResults());
    assertType('Hypervel\Database\Eloquent\Relations\MorphOne<Hypervel\Types\Relations\Comment, Hypervel\Types\Relations\Post>', $post->latestComment());

    assertType('Hypervel\Database\Eloquent\Relations\MorphTo<Hypervel\Database\Eloquent\Model, Hypervel\Types\Relations\Comment>', $comment->commentable());
    assertType('Hypervel\Database\Eloquent\Model|null', $comment->commentable()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<(int|string), Hypervel\Types\Relations\Comment>', $comment->commentable()->getEager());
    assertType('Hypervel\Database\Eloquent\Model', $comment->commentable()->createModelByType('foo'));
    assertType('Hypervel\Types\Relations\Comment', $comment->commentable()->associate(new Post));
    assertType('Hypervel\Types\Relations\Comment', $comment->commentable()->dissociate());

    assertType("Hypervel\\Database\\Eloquent\\Relations\\MorphToMany<Hypervel\\Types\\Relations\\Tag, Hypervel\\Types\\Relations\\Post, Hypervel\\Database\\Eloquent\\Relations\\MorphPivot, 'pivot'>", $post->tags());
    assertType('Hypervel\Database\Eloquent\Relations\MorphPivot', $post->tags()->newExistingPivot());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Tag&object{pivot: Hypervel\Database\Eloquent\Relations\MorphPivot}>', $post->tags()->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Tag&object{pivot: Hypervel\Database\Eloquent\Relations\MorphPivot}>', $post->tags()->get());

    assertType('42', Relation::noConstraints(fn () => 42));
}

function customPivotAccessors(User $user, Post $post, string $accessor, bool $condition): void
{
    $roles = $user->customTenantRoles();

    assertType("Hypervel\\Database\\Eloquent\\Relations\\BelongsToMany<Hypervel\\Types\\Relations\\Role, Hypervel\\Types\\Relations\\User, Hypervel\\Types\\Relations\\Tenant, 'tenant'>", $roles);
    assertType('Hypervel\Types\Relations\Tenant', $roles->firstOrFail()->tenant);
    assertType('(Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant})|null', $roles->first());
    assertType('Hypervel\Types\Relations\Tenant', $roles->findOrFail(1)->tenant);
    // These methods do not guarantee a hydrated pivot on the returned model.
    assertType('Hypervel\Types\Relations\Role', $roles->firstOrNew());
    assertType('Hypervel\Types\Relations\Role', $roles->firstOrCreate());
    assertType('Hypervel\Types\Relations\Role', $roles->create());
    assertType('Hypervel\Types\Relations\Role', $roles->save(new Role));
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>', $roles->get());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>', $roles->getResults());
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>', $roles->findMany([1, 2]));
    assertType('Hypervel\Pagination\LengthAwarePaginator<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}, Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>>', $roles->paginate());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>', $roles->cursor());
    assertType('Hypervel\Support\LazyCollection<int, Hypervel\Types\Relations\Role&object{tenant: Hypervel\Types\Relations\Tenant}>', $roles->lazy());
    assertType('Hypervel\Types\Relations\Tenant', $user->tenantRoles()->as('tenant')->firstOrFail()->tenant);
    assertType('Hypervel\Database\Eloquent\Relations\MorphPivot', $post->tags()->as('tagging')->firstOrFail()->tagging);
    assertType('Hypervel\Database\Eloquent\Collection<int, Hypervel\Types\Relations\Tag&object{tagging: Hypervel\Database\Eloquent\Relations\MorphPivot}>', $post->tags()->as('tagging')->get());

    $tags = $post->tags();
    assertType('class-string<Hypervel\Database\Eloquent\Relations\Pivot>', $tags->getPivotClass());
    $tags->wherePivot(function ($query): void {
        assertType('Hypervel\Database\Eloquent\Relations\Pivot', $query->getModel());
    });
    $tags->using(Tagging::class);
    assertType('Hypervel\Types\Relations\Tagging', $tags->newPivot());
    $tags->orWherePivot(function ($query): void {
        assertType('Hypervel\Types\Relations\Tagging', $query->getModel());
    });

    assertType('Hypervel\Types\Relations\Role|null', $user->roles()->as($accessor)->first());
    assertType('(Hypervel\Types\Relations\Role&object{one?: Hypervel\Database\Eloquent\Relations\Pivot, two?: Hypervel\Database\Eloquent\Relations\Pivot})|null', $user->roles()->as($condition ? 'one' : 'two')->first());
}

class User extends Model
{
    /** @return HasOne<Address, $this> */
    public function address(): HasOne
    {
        $hasOne = $this->hasOne(Address::class);
        assertType('Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Address, $this(Hypervel\Types\Relations\User)>', $hasOne);

        return $hasOne;
    }

    /** @return HasMany<Post, $this> */
    public function posts(): HasMany
    {
        $hasMany = $this->hasMany(Post::class);
        assertType('Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Post, $this(Hypervel\Types\Relations\User)>', $hasMany);

        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Comment, Hypervel\Types\Relations\Post, $this(Hypervel\Types\Relations\User)>',
            $this->through($hasMany)->has(fn ($post) => $post->comments()),
        );

        return $hasMany;
    }

    /** @return HasOne<Post, $this> */
    public function latestPost(): HasOne
    {
        $post = $this->posts()->one();
        assertType('Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Post, $this(Hypervel\Types\Relations\User)>', $post);

        return $post;
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        $belongsToMany = $this->belongsToMany(Role::class);
        assertType('Hypervel\Database\Eloquent\Relations\BelongsToMany<Hypervel\Types\Relations\Role, $this(Hypervel\Types\Relations\User), Hypervel\Database\Eloquent\Relations\Pivot, \'pivot\'>', $belongsToMany);

        return $belongsToMany;
    }

    /** @return BelongsToMany<Role, $this, Tenant> */
    public function tenantRoles(): BelongsToMany
    {
        $belongsToMany = $this->belongsToMany(Role::class)->using(Tenant::class);
        assertType('Hypervel\Database\Eloquent\Relations\BelongsToMany<Hypervel\Types\Relations\Role, $this(Hypervel\Types\Relations\User), Hypervel\Types\Relations\Tenant, \'pivot\'>', $belongsToMany);
        assertType('Hypervel\Types\Relations\Tenant', $belongsToMany->newPivot());

        $belongsToManyShorthand = $this->belongsToMany(Role::class, Tenant::class);
        assertType('Hypervel\Database\Eloquent\Relations\BelongsToMany<Hypervel\Types\Relations\Role, $this(Hypervel\Types\Relations\User), Hypervel\Types\Relations\Tenant, \'pivot\'>', $belongsToManyShorthand);

        return $belongsToMany;
    }

    /**
     * Get the roles with a custom pivot accessor.
     *
     * @return BelongsToMany<Role, $this, Tenant, 'tenant'>
     */
    public function customTenantRoles(): BelongsToMany
    {
        return $this->tenantRoles()->as('tenant');
    }

    /** @return HasOne<Mechanic, $this> */
    public function mechanic(): HasOne
    {
        return $this->hasOne(Mechanic::class);
    }

    /** @return HasMany<Mechanic, $this> */
    public function mechanics(): HasMany
    {
        return $this->hasMany(Mechanic::class);
    }

    /** @return HasOneThrough<Car, Mechanic, $this> */
    public function car(): HasOneThrough
    {
        $hasOneThrough = $this->hasOneThrough(Car::class, Mechanic::class);
        assertType('Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Car, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>', $hasOneThrough);

        $through = $this->through('mechanic');
        assertType(
            'Hypervel\Database\Eloquent\PendingHasThroughRelationship<Hypervel\Database\Eloquent\Model, $this(Hypervel\Types\Relations\User), Hypervel\Database\Eloquent\Relations\HasOneOrMany<Hypervel\Database\Eloquent\Model, $this(Hypervel\Types\Relations\User), *>>',
            $through,
        );
        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Database\Eloquent\Model, Hypervel\Database\Eloquent\Model, $this(Hypervel\Types\Relations\User)>|Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Database\Eloquent\Model, Hypervel\Database\Eloquent\Model, $this(Hypervel\Types\Relations\User)>',
            $through->has('car'),
        );

        $through = $this->through($this->mechanic());
        assertType(
            'Hypervel\Database\Eloquent\PendingHasThroughRelationship<Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User), Hypervel\Database\Eloquent\Relations\HasOne<Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>>',
            $through,
        );
        assertType(
            'Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Car, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>',
            $through->has(function ($mechanic) {
                assertType('Hypervel\Types\Relations\Mechanic', $mechanic);

                return $mechanic->car();
            }),
        );

        return $hasOneThrough;
    }

    /** @return HasManyThrough<Car, Mechanic, $this> */
    public function cars(): HasManyThrough
    {
        $through = $this->through($this->mechanics());
        assertType(
            'Hypervel\Database\Eloquent\PendingHasThroughRelationship<Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User), Hypervel\Database\Eloquent\Relations\HasMany<Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>>',
            $through,
        );
        $hasManyThrough = $through->has(function ($mechanic) {
            assertType('Hypervel\Types\Relations\Mechanic', $mechanic);

            return $mechanic->car();
        });
        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Car, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>',
            $hasManyThrough,
        );

        return $hasManyThrough;
    }

    /** @return HasManyThrough<Part, Mechanic, $this> */
    public function parts(): HasManyThrough
    {
        $hasManyThrough = $this->hasManyThrough(Part::class, Mechanic::class);
        assertType('Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>', $hasManyThrough);

        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>',
            $this->through($this->mechanic())->has(fn ($mechanic) => $mechanic->parts()),
        );
        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>',
            $this->through($this->mechanic())->has(fn ($mechanic) => $mechanic->morphMany(Part::class, 'partable')),
        );

        return $hasManyThrough;
    }

    /** @return HasOneThrough<Part, Mechanic, $this> */
    public function firstPart(): HasOneThrough
    {
        $part = $this->parts()->one();
        assertType('Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Part, Hypervel\Types\Relations\Mechanic, $this(Hypervel\Types\Relations\User)>', $part);

        return $part;
    }
}

class Post extends Model
{
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        $belongsTo = $this->belongsTo(User::class);
        assertType('Hypervel\Database\Eloquent\Relations\BelongsTo<Hypervel\Types\Relations\User, $this(Hypervel\Types\Relations\Post)>', $belongsTo);

        return $belongsTo;
    }

    /** @return MorphOne<Image, $this> */
    public function image(): MorphOne
    {
        $morphOne = $this->morphOne(Image::class, 'imageable');
        assertType('Hypervel\Database\Eloquent\Relations\MorphOne<Hypervel\Types\Relations\Image, $this(Hypervel\Types\Relations\Post)>', $morphOne);

        return $morphOne;
    }

    /** @return MorphMany<Comment, $this> */
    public function comments(): MorphMany
    {
        $morphMany = $this->morphMany(Comment::class, 'commentable');
        assertType('Hypervel\Database\Eloquent\Relations\MorphMany<Hypervel\Types\Relations\Comment, $this(Hypervel\Types\Relations\Post)>', $morphMany);

        assertType(
            'Hypervel\Database\Eloquent\Relations\HasManyThrough<Hypervel\Types\Relations\Image, Hypervel\Types\Relations\Comment, $this(Hypervel\Types\Relations\Post)>',
            $this->through($morphMany)->has(fn ($comment) => $comment->hasOne(Image::class)),
        );

        return $morphMany;
    }

    /** @return MorphOne<Comment, $this> */
    public function latestComment(): MorphOne
    {
        $comment = $this->comments()->one();
        assertType('Hypervel\Database\Eloquent\Relations\MorphOne<Hypervel\Types\Relations\Comment, $this(Hypervel\Types\Relations\Post)>', $comment);

        assertType(
            'Hypervel\Database\Eloquent\Relations\HasOneThrough<Hypervel\Types\Relations\Image, Hypervel\Types\Relations\Comment, $this(Hypervel\Types\Relations\Post)>',
            $this->through($comment)->has(fn ($comment) => $comment->hasOne(Image::class)),
        );

        return $comment;
    }

    /** @return MorphToMany<Tag, $this> */
    public function tags(): MorphToMany
    {
        $morphToMany = $this->morphedByMany(Tag::class, 'taggable');
        assertType('Hypervel\Database\Eloquent\Relations\MorphToMany<Hypervel\Types\Relations\Tag, $this(Hypervel\Types\Relations\Post), Hypervel\Database\Eloquent\Relations\MorphPivot, \'pivot\'>', $morphToMany);

        return $morphToMany;
    }
}

class Comment extends Model
{
    /** @return MorphTo<Model, $this> */
    public function commentable(): MorphTo
    {
        $morphTo = $this->morphTo();
        assertType('Hypervel\Database\Eloquent\Relations\MorphTo<Hypervel\Database\Eloquent\Model, $this(Hypervel\Types\Relations\Comment)>', $morphTo);

        return $morphTo;
    }
}

class Tag extends Model
{
    /** @return MorphToMany<Post, $this> */
    public function posts(): MorphToMany
    {
        $morphToMany = $this->morphToMany(Post::class, 'taggable');
        assertType('Hypervel\Database\Eloquent\Relations\MorphToMany<Hypervel\Types\Relations\Post, $this(Hypervel\Types\Relations\Tag), Hypervel\Database\Eloquent\Relations\MorphPivot, \'pivot\'>', $morphToMany);

        return $morphToMany;
    }
}

class Mechanic extends Model
{
    /** @return HasOne<Car, $this> */
    public function car(): HasOne
    {
        return $this->hasOne(Car::class);
    }

    /** @return HasMany<Part, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(Part::class);
    }
}

class ChildUser extends User
{
}
class Address extends Model
{
}
class Role extends Model
{
}
class Tenant extends Pivot
{
}
class Tagging extends MorphPivot
{
}
class Car extends Model
{
}
class Part extends Model
{
}
class Image extends Model
{
}
