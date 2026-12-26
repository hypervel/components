<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentMorphToTouchesTest;

use Hypervel\Database\Eloquent\Casts\AsArrayObject;
use Hypervel\Database\Eloquent\MissingAttributeException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Database\Fixtures\Models\MorphToTarget\Post;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;

class EloquentMorphToTouchesTest extends DatabaseTestCase
{
    /**
     * Create the test tables and related models.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->timestamps();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->nullableMorphs('commentable');
            $table->text('settings')->nullable();
        });

        Post::create();
    }

    public function testNotNull(): void
    {
        $comment = (new Comment)->commentable()->associate(Post::first());

        DB::enableQueryLog();

        $comment->save();

        $this->assertCount(2, DB::getQueryLog());
    }

    public function testProjectedMorphIdCannotReadOrTouchTheSourceRow(): void
    {
        $post = Post::firstOrFail();
        $comment = new Comment;
        $settings = '{ "mode": "live" }';
        $comment->setAttribute('settings', $settings);
        $comment->commentable()->associate($post);
        $comment->save();
        $partial = Comment::query()->select('id', 'commentable_id', 'settings')->findOrFail($comment->getKey());
        $partial->mergeCasts(['settings' => AsArrayObject::class]);
        $this->assertSame('live', $partial->settings['mode']);
        $this->assertSame($partial->getKey(), $post->getKey());

        DB::enableQueryLog();
        foreach ([
            fn () => $partial->commentable,
            fn () => $partial->commentable()->withDefault(['label' => 'unknown'])->getResults(),
            fn () => $partial->commentable()->is($partial),
        ] as $read) {
            try {
                $read();
                $this->fail('The missing morph type was ignored.');
            } catch (MissingAttributeException $exception) {
                $this->assertStringContainsString('[commentable_type]', $exception->getMessage());
            }
        }

        $partial->commentable()->touch();
        $this->assertSame([], DB::getQueryLog());
        $this->assertNull($partial->commentable()->value('id'));

        $this->assertSame($settings, $partial->rawSettings());
        $partial->commentable()->associate($post);
        $this->assertTrue($post->is($partial->commentable));

        $partial->setAttribute('commentable_type', null);
        $this->assertFalse($partial->commentable()->is($partial));
    }

    public function testNull(): void
    {
        DB::enableQueryLog();

        Comment::create();

        $this->assertCount(1, DB::getQueryLog());
    }
}

class Comment extends Model
{
    public bool $timestamps = false;

    protected array $touches = ['commentable'];

    /**
     * Read the stored JSON without writing back the cached cast.
     */
    public function rawSettings(): string
    {
        return $this->attributes['settings'];
    }

    /**
     * Get the model that owns the comment.
     */
    public function commentable(): MorphTo
    {
        return $this->morphTo(null, null, null, 'id');
    }
}
