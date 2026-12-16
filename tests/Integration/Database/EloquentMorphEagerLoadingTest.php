<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentMorphEagerLoadingTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Database\Fixtures\Models\Comment;
use Hypervel\Tests\Database\Fixtures\Models\MorphEagerLoading\Video;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

class EloquentMorphEagerLoadingTest extends DatabaseTestCase
{
    /**
     * Create the test tables and related models.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->softDeletes();
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->increments('post_id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('videos', function (Blueprint $table) {
            $table->increments('video_id');
        });

        Schema::create('actions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('target_type');
            $table->integer('target_id');
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('commentable_type');
            $table->integer('commentable_id');
        });

        $user = User::create();
        $user2 = User::forceCreate(['deleted_at' => now()]);

        $post = tap((new Post)->user()->associate($user))->save();

        $video = Video::create();

        (new Comment)->commentable()->associate($post)->save();
        (new Comment)->commentable()->associate($video)->save();

        (new Action)->target()->associate($video)->save();
        (new Action)->target()->associate($user2)->save();
    }

    public function testWithMorphLoading(): void
    {
        $comments = Comment::query()
            ->with(['commentable' => function (MorphTo $morphTo) {
                $morphTo->morphWith([Post::class => ['user']]);
            }])
            ->get();

        $this->assertCount(2, $comments);

        $this->assertTrue($comments[0]->relationLoaded('commentable'));
        $this->assertInstanceOf(Post::class, $comments[0]->getRelation('commentable'));
        $this->assertTrue($comments[0]->commentable->relationLoaded('user'));
        $this->assertTrue($comments[1]->relationLoaded('commentable'));
        $this->assertInstanceOf(Video::class, $comments[1]->getRelation('commentable'));
    }

    public function testMorphLoadsPreserveNumericNamesAndSharedConstraints(): void
    {
        Post::resolveRelationUsing('0', static fn (Post $post) => $post->user());
        Post::resolveRelationUsing('1', static fn (Post $post) => $post->user());

        $comment = Comment::query()->where('commentable_type', Post::class)
            ->with(['commentable' => static function (MorphTo $relation): void {
                $relation->with('0', static fn (BelongsTo $user) => $user->whereKey(-1));
                $relation->morphWith([Post::class => [
                    'user',
                    '1' => static fn (BelongsTo $user) => $user->whereKey(-1),
                    '0',
                ]]);
            }])->firstOrFail();

        $post = $comment->getRelation('commentable');
        $this->assertInstanceOf(User::class, $post->getRelation('user'));
        $this->assertNull($post->getRelation('0'));
        $this->assertNull($post->getRelation('1'));
    }

    public function testWithMorphLoadingWithMorphMap(): void
    {
        Relation::morphMap(['post' => Post::class]);

        Comment::where('commentable_type', Post::class)->update(['commentable_type' => 'post']);

        $comments = Comment::query()
            ->with(['commentable' => function (MorphTo $morphTo): void {
                $morphTo->morphWith(['post' => ['user']]);
            }])
            ->orderBy('id')
            ->get();

        $this->assertInstanceOf(Post::class, $comments[0]->commentable);
        $this->assertTrue($comments[0]->commentable->relationLoaded('user'));
    }

    public function testWithMorphLoadingWithSingleRelation(): void
    {
        $comments = Comment::query()
            ->with(['commentable' => function (MorphTo $morphTo) {
                $morphTo->morphWith([Post::class => 'user']);
            }])
            ->get();

        $this->assertTrue($comments[0]->relationLoaded('commentable'));
        $this->assertTrue($comments[0]->commentable->relationLoaded('user'));
    }

    public function testMorphLoadingMixedWithTrashedRelations(): void
    {
        $action = Action::query()
            ->with('target')
            ->get();

        $this->assertCount(2, $action);

        $this->assertTrue($action[0]->relationLoaded('target'));
        $this->assertInstanceOf(Video::class, $action[0]->getRelation('target'));
        $this->assertTrue($action[1]->relationLoaded('target'));
        $this->assertInstanceOf(User::class, $action[1]->getRelation('target'));
    }

    public function testMorphWithTrashedRelationLazyLoading(): void
    {
        $deletedUser = User::forceCreate(['deleted_at' => now()]);

        $action = new Action;
        $action->target()->associate($deletedUser)->save();

        // model is already set via associate and not retrieved from the database
        $this->assertInstanceOf(User::class, $action->target);

        $action->unsetRelation('target');

        $this->assertInstanceOf(User::class, $action->target);
    }
}

class Action extends Model
{
    public bool $timestamps = false;

    /**
     * Get the action's target, including trashed models.
     */
    public function target(): MorphTo
    {
        return $this->morphTo()->withTrashed();
    }
}

class Post extends Model
{
    public bool $timestamps = false;

    protected ?string $primaryKey = 'post_id';

    /**
     * Get the post's user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

class User extends Model
{
    use SoftDeletes;

    public bool $timestamps = false;
}
