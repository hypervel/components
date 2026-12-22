<?php

declare(strict_types=1);

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Support\Stringable;

use function PHPStan\Testing\assertType;

$collection = User::all();
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection);

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->duplicates());
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->duplicatesStrict());
assertType('Hypervel\Support\Collection<(int|string), mixed>', $collection->duplicates('name'));
assertType('Hypervel\Support\Collection<(int|string), mixed>', $collection->duplicatesStrict('name'));

assertType('User|null', $collection->find(1));
assertType("'string'|User", $collection->find(1, 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->find([1]));
assertType('User', $collection->findOrFail(1));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->findOrFail([1]));
assertType('User|null', $collection->find(new User));
assertType('User', $collection->findOrFail(new User));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->findOrFail(collect([1])));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->load('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->load(['string']));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->load(['string' => ['foo' => fn ($q) => $q]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->load(['string' => function ($query) {
    // assertType('Hypervel\Database\Eloquent\Relations\Relation<*,*,*>', $query);
}]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate('string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate(['string'], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate(['string' => []], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate(['string'], 'string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}], 'string', 'string'));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadCount('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadCount(['string']));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadCount(['string' => []]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadCount(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMax('string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMax(['string'], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMax(['string' => []], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMax(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}], 'string'));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMin('string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMin(['string'], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMin(['string' => []], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMin(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}], 'string'));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadSum('string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadSum(['string'], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadSum(['string' => []], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadSum(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}], 'string'));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAvg('string', 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAvg(['string'], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAvg(['string' => []], 'string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAvg(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}], 'string'));

/**
 * Check expression columns on deferred relationship aggregates.
 *
 * @param Collection<int, User> $collection
 */
function assertEloquentCollectionAggregateExpressionTypes(Collection $collection, Expression $expression): void
{
    assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAggregate('posts', $expression, 'sum'));
    assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMax('posts', $expression));
    assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMin('posts', $expression));
    assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadSum('posts', $expression));
    assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadAvg('posts', $expression));
}

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadExists('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadExists(['string']));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadExists(['string' => []]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadExists(['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMissing('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMissing(['string']));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMissing(['string' => ['foo' => fn ($q) => $q]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMissing(['string' => function ($query) {
    // assertType('Hypervel\Database\Eloquent\Relations\Relation<*,*,*>', $query);
}]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorph('string', [User::class => ['string']]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorph('string', [User::class => ['string' => ['foo' => fn ($q) => $q]]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorph('string', [User::class => ['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Relations\Relation<*, *, *>', $query);
}]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorph('string', [User::class => 'string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorphCount('string', [User::class => ['string']]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorphCount('string', [User::class => ['foo' => fn ($q) => $q]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorphCount('string', [User::class => ['string' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}]]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorphCount('string', [User::class => 'string']));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorph('string', [2 => ['string']]));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->loadMorphCount('string', [2 => ['string' => []]]));

assertType('bool', $collection->contains(function ($user) {
    assertType('User', $user);

    return true;
}));
assertType('bool', $collection->contains('string', '=', 'string'));

assertType('array<int|string|null>', $collection->modelKeys());

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->merge($collection));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->merge([new User]));

assertType(
    'Hypervel\Database\Eloquent\Collection<int, User>',
    $collection->map(function ($user, $int) {
        assertType('User', $user);
        assertType('int', $int);

        return new User;
    })
);

assertType(
    'Hypervel\Database\Eloquent\Collection<int, User>',
    $collection->mapWithKeys(function ($user, $int) {
        assertType('User', $user);
        assertType('int', $int);

        return [new User];
    })
);
assertType(
    'Hypervel\Database\Eloquent\Collection<string, User>',
    $collection->mapWithKeys(function ($user, $int) {
        return ['string' => new User];
    })
);

assertType(
    'Hypervel\Support\Collection<int, User>',
    $collection->flatMap(function ($user, $int) {
        assertType('User', $user);
        assertType('int', $int);

        return [$user];
    })
);

assertType('Hypervel\Support\Collection<int, stdClass>', $collection->mapInto(stdClass::class));

assertType('Hypervel\Database\Eloquent\Collection<(int|string), Hypervel\Database\Eloquent\Collection<int, User>>', $collection->groupBy('name'));
assertType('Hypervel\Support\Collection<(int|string), Hypervel\Support\Collection<(int|string), mixed>>', $collection->groupBy(['name', 'email']));

assertType(
    'Hypervel\Database\Eloquent\Collection<int, User>',
    $collection->fresh()
);
assertType(
    'Hypervel\Database\Eloquent\Collection<int, User>',
    $collection->fresh('string')
);
assertType(
    'Hypervel\Database\Eloquent\Collection<int, User>',
    $collection->fresh(['string'])
);
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->fresh(['string' => function ($relation) {
    assertType('Hypervel\Database\Eloquent\Relations\Relation<*, *, *>', $relation);
}]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->diff($collection));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->diff([new User]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->intersect($collection));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->intersect([new User]));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->unique());
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->unique(function ($user, $int) {
    assertType('User', $user);
    assertType('int', $int);

    return $user->getTable();
}));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->unique('string'));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->only(null));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->only(['string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->except(null));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->except(['string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->makeHidden('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->makeHidden(['string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->makeVisible('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->makeVisible(['string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->append('string'));
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->append(['string']));

assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->unique());
assertType('Hypervel\Database\Eloquent\Collection<int, User>', $collection->uniqueStrict());

assertType('array<User>', $collection->getDictionary());
assertType('array<User>', $collection->getDictionary($collection));
assertType('array<User>', $collection->getDictionary([new User]));

assertType('Hypervel\Support\Collection<(int|string), mixed>', $collection->pluck('string'));
assertType('Hypervel\Support\Collection<(int|string), mixed>', $collection->pluck(['string']));
assertType('Hypervel\Support\Collection<(int|string), int>', $collection->pluck(fn (User $user): int => 1));
assertType('Hypervel\Support\Collection<string, mixed>', $collection->pluck('string', fn (User $user): string => 'key'));
assertType('Hypervel\Support\Collection<string, mixed>', $collection->pluck('string', fn (User $user) => 'key'));
assertType('Hypervel\Support\Collection<int, string>', $collection->pluck(fn (User $user): string => 'value', fn (User $user): int => 1));
assertType('Hypervel\Support\Collection<string, int>', $collection->pluck(fn (User $user): int => 1, fn (User $user): Stringable => new Stringable('key')));

assertType('Hypervel\Support\Collection<int, int>', $collection->keys());

assertType('Hypervel\Support\Collection<int, Hypervel\Support\Collection<int, int|User|null>>', $collection->zip([1]));
assertType('Hypervel\Support\Collection<int, Hypervel\Support\Collection<int, string|User|null>>', $collection->zip(['string']));

assertType('Hypervel\Support\Collection<int, mixed>', $collection->collapse());

assertType('Hypervel\Support\Collection<int, mixed>', $collection->flatten());
assertType('Hypervel\Support\Collection<int, mixed>', $collection->flatten(4));

assertType('Hypervel\Support\Collection<(int|string), int>', $collection->flip());

assertType('Hypervel\Support\Collection<int, int|User>', $collection->pad(2, 0));
assertType('Hypervel\Support\Collection<int, string|User>', $collection->pad(2, 'string'));
assertType('Hypervel\Support\Collection<int|string, int|User>', (new Collection(['first' => new User]))->pad(2, 0));

assertType('class-string<Hypervel\Database\Eloquent\Model>|null', $collection->getQueueableClass());

assertType('array<int, mixed>', $collection->getQueueableIds());

assertType('array<int, string>', $collection->getQueueableRelations());

assertType('Hypervel\Database\Eloquent\Builder<User>', $collection->toQuery());
