<?php

declare(strict_types=1);

use Hypervel\Contracts\Pagination\CursorPaginator as CursorPaginatorContract;
use Hypervel\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Hypervel\Contracts\Pagination\Paginator as PaginatorContract;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Pagination\CursorPaginator;
use Hypervel\Pagination\LengthAwarePaginator;
use Hypervel\Pagination\Paginator;
use Hypervel\Support\Collection;

use function PHPStan\Testing\assertType;

$items = new EloquentCollection([new Post, new Post, new Post]);

/** @var Paginator<int, Post> $paginator */
$paginator = new Paginator($items, 1, 1);

assertType('array<int, Post>', $paginator->items());
assertType('ArrayIterator<int, Post>', $paginator->getIterator());

assertType('string|null', $paginator->fragment());
assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->fragment('foo'));
assertType('Hypervel\Contracts\Support\Htmlable', $paginator->links());
assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorph('parentable', [Post::class => ['comments' => function ($relation) {
    assertType('Hypervel\Database\Eloquent\Relations\Relation<*, *, *>', $relation);
}]]));
assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorphCount('parentable', [Post::class => ['comments' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}]]));
assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorph('parentable', [Post::class => 'comments']));
assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorphCount('parentable', [Post::class => 'comments']));

foreach (['post', 2] as $alias) {
    assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorph('parentable', [$alias => ['comments']]));
    assertType('Hypervel\Pagination\Paginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $paginator->loadMorphCount('parentable', [$alias => ['comments' => []]]));
}

$paginator->each(function ($post) {
    assertType('Post', $post);
});

foreach ($paginator as $post) {
    assertType('Post', $post);
}

$paginatorWithReplacedCollection = clone $paginator;
$paginatorWithReplacedCollection->setCollection(new Collection([
    'first' => ['id' => 1],
]));

assertType('Hypervel\Pagination\Paginator<string, array{id: 1}, Hypervel\Support\Collection<string, array{id: 1}>>', $paginatorWithReplacedCollection);

/** @var LengthAwarePaginator<int, Post> $lengthAwarePaginator */
$lengthAwarePaginator = new LengthAwarePaginator($items, 1, 1);

assertType('array<int, Post>', $lengthAwarePaginator->items());
assertType('ArrayIterator<int, Post>', $lengthAwarePaginator->getIterator());

$lengthAwarePaginator->each(function ($post) {
    assertType('Post', $post);
});

foreach ($lengthAwarePaginator as $post) {
    assertType('Post', $post);
}

/** @var CursorPaginator<int, Post> $cursorPaginator */
$cursorPaginator = new CursorPaginator($items, 1);

assertType('array<int, Post>', $cursorPaginator->items());
assertType('ArrayIterator<int, Post>', $cursorPaginator->getIterator());

assertType('string|null', $cursorPaginator->fragment());
assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->fragment('foo'));
assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorph('parentable', [Post::class => ['comments' => function ($relation) {
    assertType('Hypervel\Database\Eloquent\Relations\Relation<*, *, *>', $relation);
}]]));
assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorphCount('parentable', [Post::class => ['comments' => function ($query) {
    assertType('Hypervel\Database\Eloquent\Builder<*>', $query);
}]]));
assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorph('parentable', [Post::class => 'comments']));
assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorphCount('parentable', [Post::class => 'comments']));

foreach (['post', 2] as $alias) {
    assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorph('parentable', [$alias => ['comments']]));
    assertType('Hypervel\Pagination\CursorPaginator<int, Post, Hypervel\Support\Collection<(int|string), mixed>>', $cursorPaginator->loadMorphCount('parentable', [$alias => ['comments' => []]]));
}

$cursorPaginator->each(function ($post) {
    assertType('Post', $post);
});

foreach ($cursorPaginator as $post) {
    assertType('Post', $post);
}

$cursorPaginatorWithReplacedCollection = clone $cursorPaginator;
$cursorPaginatorWithReplacedCollection->setCollection(new Collection([
    'first' => ['id' => 1],
]));

assertType('Hypervel\Pagination\CursorPaginator<string, array{id: 1}, Hypervel\Support\Collection<string, array{id: 1}>>', $cursorPaginatorWithReplacedCollection);

$throughPaginator = clone $cursorPaginator;
$throughPaginator->through(function ($post, $key): array {
    assertType('int', $key);
    assertType('Post', $post);

    return [
        'id' => $key,
        'post' => $post,
    ];
});

assertType('Hypervel\Pagination\CursorPaginator<int, array{id: int, post: Post}, Hypervel\Support\Collection<int, array{id: int, post: Post}>>', $throughPaginator);

/** @var PaginatorContract<int, Post> $paginatorContract */
assertType('Hypervel\Contracts\Support\Htmlable', $paginatorContract->render());
$chainedPaginatorContract = $paginatorContract->through(function ($post, $key): array {
    assertType('int', $key);
    assertType('Post', $post);

    return ['id' => $key, 'post' => $post];
});
assertType('Hypervel\Contracts\Pagination\Paginator<int, array{id: int, post: Post}>', $paginatorContract);
assertType('Hypervel\Contracts\Pagination\Paginator<int, array{id: int, post: Post}>', $chainedPaginatorContract);

/** @var LengthAwarePaginatorContract<int, Post> $lengthAwareContract */
$lengthAwareContract = $lengthAwarePaginator;
$chainedLengthAwareContract = $lengthAwareContract->through(function ($post, $key): array {
    assertType('int', $key);
    assertType('Post', $post);

    return ['id' => $key, 'post' => $post];
});
assertType('Hypervel\Contracts\Pagination\LengthAwarePaginator<int, array{id: int, post: Post}>', $lengthAwareContract);
assertType('Hypervel\Contracts\Pagination\LengthAwarePaginator<int, array{id: int, post: Post}>', $chainedLengthAwareContract);

/** @var CursorPaginatorContract<int, Post> $cursorPaginatorContract */
assertType('Hypervel\Contracts\Support\Htmlable', $cursorPaginatorContract->render());
$chainedCursorContract = $cursorPaginatorContract->through(function ($post, $key): array {
    assertType('int', $key);
    assertType('Post', $post);

    return ['id' => $key, 'post' => $post];
});
assertType('Hypervel\Contracts\Pagination\CursorPaginator<int, array{id: int, post: Post}>', $cursorPaginatorContract);
assertType('Hypervel\Contracts\Pagination\CursorPaginator<int, array{id: int, post: Post}>', $chainedCursorContract);
