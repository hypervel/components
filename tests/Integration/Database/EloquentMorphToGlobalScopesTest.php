<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentMorphToGlobalScopesTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Eloquent\SoftDeletingScope;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Database\Fixtures\Models\Comment;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WeakReference;

use function gc_disable;
use function gc_enable;
use function gc_enabled;

class EloquentMorphToGlobalScopesTest extends DatabaseTestCase
{
    /**
     * Create the test tables and related models.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->softDeletes();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('commentable_type');
            $table->integer('commentable_id');
        });

        $post = Post::create();
        (new Comment)->commentable()->associate($post)->save();

        $post = tap(Post::create())->delete();
        (new Comment)->commentable()->associate($post)->save();
    }

    public function testWithGlobalScopes(): void
    {
        $comments = Comment::with('commentable')->get();

        $this->assertNotNull($comments[0]->commentable);
        $this->assertNull($comments[1]->commentable);
    }

    public function testWithoutGlobalScope(): void
    {
        $comments = Comment::with(['commentable' => function ($query) {
            $query->withoutGlobalScopes([SoftDeletingScope::class]);
        }])->get();

        $this->assertNotNull($comments[0]->commentable);
        $this->assertNotNull($comments[1]->commentable);
    }

    public function testWithoutGlobalScopes(): void
    {
        $comments = Comment::with(['commentable' => function ($query) {
            $query->withoutGlobalScopes();
        }])->get();

        $this->assertNotNull($comments[0]->commentable);
        $this->assertNotNull($comments[1]->commentable);
    }

    #[DataProvider('softDeleteConstraints')]
    public function testRelationIsReleasedWithoutGarbageCollectionAfterSoftDeleteConstraint(string $method): void
    {
        $comment = Comment::first();
        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $relation = $comment->commentable()->{$method}();

            $reference = WeakReference::create($relation);
            unset($relation);

            $this->assertNull($reference->get());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }
        }
    }

    /**
     * Provide the soft delete constraints.
     */
    public static function softDeleteConstraints(): array
    {
        return [
            'withTrashed' => ['withTrashed'],
            'withoutTrashed' => ['withoutTrashed'],
            'onlyTrashed' => ['onlyTrashed'],
        ];
    }

    public function testLazyLoading(): void
    {
        $comment = Comment::latest('id')->first();
        $post = $comment->commentable()->withoutGlobalScopes()->first();

        $this->assertNotNull($post);
    }
}

class Post extends Model
{
    use SoftDeletes;

    public bool $timestamps = false;
}
