<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentCollectionLoadMissingTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

class EloquentCollectionLoadMissingTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
        });

        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('parent_id')->nullable();
            $table->unsignedInteger('post_id');
        });

        Schema::create('revisions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('comment_id');
        });

        Schema::create('post_relations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
        });

        Schema::create('post_sub_relations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_relation_id');
        });

        Schema::create('post_sub_sub_relations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_sub_relation_id');
        });

        Schema::create('videos', function (Blueprint $table) {
            $table->increments('id');
        });

        Schema::create('images', function (Blueprint $table) {
            $table->increments('id');
            $table->morphs('imageable');
            $table->string('name');
        });

        Schema::create('activities', function (Blueprint $table) {
            $table->increments('id');
            $table->morphs('subject');
        });

        User::create();

        Post::insert([
            ['user_id' => 1],
            ['user_id' => 1],
        ]);

        Comment::insert([
            ['parent_id' => null, 'post_id' => 1],
            ['parent_id' => 1, 'post_id' => 1],
            ['parent_id' => 2, 'post_id' => 1],
        ]);

        Revision::create(['comment_id' => 1]);

        PostRelation::create(['post_id' => 2]);
        PostSubRelation::create(['post_relation_id' => 1]);
        PostSubSubRelation::create(['post_sub_relation_id' => 1]);
    }

    public function testLoadMissing(): void
    {
        $posts = Post::with('comments', 'user')->get();

        DB::enableQueryLog();

        $posts->loadMissing('comments.parent.revisions:revisions.comment_id', 'user:id');

        $this->assertCount(2, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertTrue($posts[0]->comments[1]->parent->relationLoaded('revisions'));
        $this->assertArrayNotHasKey('id', $posts[0]->comments[1]->parent->revisions[0]->getAttributes());
    }

    public function testPositionalConstraintsDoNotTargetAnIntegerRelationshipKey(): void
    {
        Post::resolveRelationUsing('1', static fn (Post $post) => $post->comments());
        $exclude = static fn (HasMany $comments) => $comments->whereKey(-1);

        foreach (['load', 'loadMissing', 'fresh'] as $method) {
            $post = Post::findOrFail(1)->{$method}('comments', $exclude);
            $this->assertEmpty($post->getRelation('comments'));
            $this->assertFalse($post->relationLoaded('1'));

            $posts = Post::query()->whereKey(1)->get()->{$method}('comments', $exclude);
            $this->assertEmpty($posts->first()->getRelation('comments'));
            $this->assertFalse($posts->first()->relationLoaded('1'));
        }

        $this->assertEmpty(Post::with('comments', $exclude)->findOrFail(1)->getRelation('comments'));
        $post = Post::with(['comments', 1 => $exclude])->findOrFail(1);
        $this->assertCount(3, $post->getRelation('comments'));
        $this->assertEmpty($post->getRelation('1'));
    }

    public function testLoadMissingWithClosure(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing(['comments.parent' => function ($query) {
            $query->select('id');
        }]);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertArrayNotHasKey('post_id', $posts[0]->comments[1]->parent->getAttributes());
    }

    public function testLoadMissingWithDuplicateRelationName(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing('comments.parent.parent');

        $this->assertCount(2, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertTrue($posts[0]->comments[1]->parent->relationLoaded('parent'));
    }

    public function testLoadMissingWithoutInitialLoad(): void
    {
        $user = User::first();
        $user->loadMissing('posts.postRelation.postSubRelations.postSubSubRelations');

        $this->assertEquals(2, $user->posts->count());
        $this->assertNull($user->posts[0]->postRelation);
        $this->assertInstanceOf(PostRelation::class, $user->posts[1]->postRelation);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations->count());
        $this->assertInstanceOf(PostSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations->count());
        $this->assertInstanceOf(PostSubSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations[0]);
    }

    public function testLoadMissingWithNestedArraySyntax(): void
    {
        $posts = Post::with('user')->get();

        DB::enableQueryLog();

        $posts->loadMissing([
            'comments' => ['parent'],
            'user',
        ]);

        $this->assertCount(2, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertTrue($posts[0]->relationLoaded('user'));
    }

    public function testLoadMissingWithMultipleDotNotationRelations(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing([
            'comments.parent',
            'user.posts',
        ]);

        $this->assertCount(3, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertTrue($posts[0]->relationLoaded('user'));
        $this->assertTrue($posts[0]->user->relationLoaded('posts'));
    }

    public function testLoadMissingWithNestedArrayWithColon(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing(['comments' => ['parent:id']]);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertArrayNotHasKey('post_id', $posts[0]->comments[1]->parent->getAttributes());
    }

    public function testLoadMissingWithNestedArray(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing(['comments' => ['parent']]);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
    }

    public function testLoadMissingWithNestedArrayWithClosure(): void
    {
        $posts = Post::with('comments')->get();

        DB::enableQueryLog();

        $posts->loadMissing(['comments' => ['parent' => function ($query) {
            $query->select('id');
        }]]);

        $this->assertCount(1, DB::getQueryLog());
        $this->assertTrue($posts[0]->comments[0]->relationLoaded('parent'));
        $this->assertArrayNotHasKey('post_id', $posts[0]->comments[1]->parent->getAttributes());
    }

    public function testLoadMissingWithMultipleNestedArrays(): void
    {
        $users = User::get();
        $users->loadMissing([
            'posts' => [
                'postRelation' => [
                    'postSubRelations' => [
                        'postSubSubRelations',
                    ],
                ],
            ],
        ]);

        $user = $users->first();
        $this->assertEquals(2, $user->posts->count());
        $this->assertNull($user->posts[0]->postRelation);
        $this->assertInstanceOf(PostRelation::class, $user->posts[1]->postRelation);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations->count());
        $this->assertInstanceOf(PostSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations->count());
        $this->assertInstanceOf(PostSubSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations[0]);
    }

    public function testLoadMissingWithNestedRelationOnMorphToOfDifferentTypes(): void
    {
        $post = Post::find(1);
        $video = Video::create();

        $post->images()->create(['name' => 'post image']);
        $video->images()->create(['name' => 'video image']);

        Activity::create(['subject_type' => Post::class, 'subject_id' => $post->id]);
        Activity::create(['subject_type' => Video::class, 'subject_id' => $video->id]);

        $activities = Activity::get();

        $activities->loadMissing('subject.images');

        $this->assertEquals(['post image'], $activities[0]->subject->images->pluck('name')->all());
        $this->assertEquals(['video image'], $activities[1]->subject->images->pluck('name')->all());
    }

    public function testLoadMissingWithMultipleNestedArraysCombinedWithDotNotation(): void
    {
        $users = User::get();
        $users->loadMissing([
            'posts' => [
                'postRelation' => [
                    'postSubRelations.postSubSubRelations',
                ],
            ],
        ]);

        $user = $users->first();
        $this->assertEquals(2, $user->posts->count());
        $this->assertNull($user->posts[0]->postRelation);
        $this->assertInstanceOf(PostRelation::class, $user->posts[1]->postRelation);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations->count());
        $this->assertInstanceOf(PostSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]);
        $this->assertEquals(1, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations->count());
        $this->assertInstanceOf(PostSubSubRelation::class, $user->posts[1]->postRelation->postSubRelations[0]->postSubSubRelations[0]);
    }
}

class Comment extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function parent()
    {
        return $this->belongsTo(self::class);
    }

    public function revisions()
    {
        return $this->hasMany(Revision::class);
    }
}

class Post extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function postRelation()
    {
        return $this->hasOne(PostRelation::class);
    }

    /**
     * Get the post's images.
     *
     * @return MorphMany<Image, $this>
     */
    public function images(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable');
    }
}

class PostRelation extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function postSubRelations()
    {
        return $this->hasMany(PostSubRelation::class);
    }
}

class PostSubRelation extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function postSubSubRelations()
    {
        return $this->hasMany(PostSubSubRelation::class);
    }
}

class PostSubSubRelation extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Revision extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class User extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    public function posts()
    {
        return $this->hasMany(Post::class);
    }
}

class Video extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Get the video's images.
     *
     * @return MorphMany<Image, $this>
     */
    public function images(): MorphMany
    {
        return $this->morphMany(Image::class, 'imageable');
    }
}

class Image extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];
}

class Activity extends Model
{
    public bool $timestamps = false;

    protected array $guarded = [];

    /**
     * Get the activity's subject.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
