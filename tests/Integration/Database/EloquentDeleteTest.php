<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentDeleteTest;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Database\Fixtures\Models\Integration\Post;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use Hypervel\Tests\Integration\Database\Fixtures\PostStringyKey;

use function in_array;
use function str_replace;
use function version_compare;

class EloquentDeleteTest extends DatabaseTestCase
{
    /**
     * Check if the current MariaDB version supports DELETE with JOIN + ORDER BY + LIMIT.
     * MariaDB 11.8.1 added support for multi-table DELETE with ORDER BY and LIMIT.
     */
    protected function mariaDbSupportsDeleteJoinLimit(): bool
    {
        if ($this->driver !== 'mariadb') {
            return false;
        }

        return version_compare($this->getConnection()->getServerVersion(), '11.8.1', '>=');
    }

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title')->nullable();
            $table->timestamps();
        });

        Schema::create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('body')->nullable();
            $table->integer('post_id');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function testDeleteUseLimitWithoutJoins(): void
    {
        $totalPosts = 10;
        $deleteLimit = 1;

        for ($i = 0; $i < $totalPosts; ++$i) {
            Post::query()->create();
        }

        // Test simple delete with limit (no join)
        Post::query()->latest('id')->limit($deleteLimit)->delete();

        $this->assertEquals($totalPosts - $deleteLimit, Post::query()->count());
    }

    public function testDeleteUseLimitWithJoins(): void
    {
        // MySQL and MariaDB before 11.8.1 do not support limited joined deletes.
        if ($this->driver === 'mysql') {
            $this->markTestSkipped('MySQL does not support LIMIT on DELETE statements with JOIN clauses.');
        }

        if ($this->driver === 'mariadb' && ! $this->mariaDbSupportsDeleteJoinLimit()) {
            $this->markTestSkipped('MariaDB < 11.8.1 does not support LIMIT on DELETE statements with JOIN clauses.');
        }

        $totalPosts = 10;
        $deleteLimit = 1;
        $whereThreshold = 8;

        for ($i = 0; $i < $totalPosts; ++$i) {
            Comment::query()->create([
                'post_id' => Post::query()->create()->id,
            ]);
        }

        // Test delete with join and limit
        Post::query()
            ->join('comments', 'comments.post_id', '=', 'posts.id')
            ->where('posts.id', '>', $whereThreshold)
            ->orderBy('posts.id')
            ->limit($deleteLimit)
            ->delete();

        $this->assertEquals($totalPosts - $deleteLimit, Post::query()->count());
    }

    public function testDeleteWithLimitAndJoinThrowsExceptionOnMySql(): void
    {
        if (! in_array($this->driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('This test only applies to MySQL/MariaDB.');
        }

        if ($this->mariaDbSupportsDeleteJoinLimit()) {
            $this->markTestSkipped('MariaDB 11.8.1+ supports LIMIT on DELETE statements with JOIN clauses.');
        }

        $this->expectException(QueryException::class);

        for ($i = 0; $i < 10; ++$i) {
            Comment::query()->create([
                'post_id' => Post::query()->create()->id,
            ]);
        }

        Post::query()
            ->join('comments', 'comments.post_id', '=', 'posts.id')
            ->where('posts.id', '>', 5)
            ->orderBy('posts.id')
            ->limit(1)
            ->delete();
    }

    public function testForceDeletedEventIsFired(): void
    {
        $role = Role::create([]);
        $this->assertInstanceOf(Role::class, $role);
        Role::observe(new RoleObserver);

        $role->delete();
        $this->assertNull(RoleObserver::$model);

        $role->forceDelete();

        $this->assertEquals($role->id, RoleObserver::$model->id);
    }

    public function testForceDeletingEventIsFired(): void
    {
        $role = Role::create([]);
        $this->assertInstanceOf(Role::class, $role);
        Role::observe(new RoleObserver);

        $role->forceDelete();

        $this->assertEquals($role->id, RoleObserver::$model->id);
    }

    public function testDeleteQuietly(): void
    {
        $_SERVER['(-_-)'] = '\(^_^)/';
        Post::deleting(fn () => $_SERVER['(-_-)'] = null);
        Post::deleted(fn () => $_SERVER['(-_-)'] = null);
        $post = Post::query()->create([]);
        $result = $post->deleteQuietly();

        $this->assertSame('\(^_^)/', $_SERVER['(-_-)']);
        $this->assertTrue($result);
        $this->assertFalse($post->exists);

        // For a soft-deleted model:
        Role::deleting(fn () => $_SERVER['(-_-)'] = null);
        Role::deleted(fn () => $_SERVER['(-_-)'] = null);
        Role::softDeleted(fn () => $_SERVER['(-_-)'] = null);
        $role = Role::create([]);
        $result = $role->deleteQuietly();
        $this->assertTrue($result);
        $this->assertSame('\(^_^)/', $_SERVER['(-_-)']);

        unset($_SERVER['(-_-)']);
    }

    public function testDestroy(): void
    {
        Schema::create('my_posts', function (Blueprint $table) {
            $table->increments('my_id');
            $table->timestamps();
        });

        PostStringyKey::unguard();
        PostStringyKey::query()->create([]);
        PostStringyKey::query()->create([]);

        PostStringyKey::query()->getConnection()->enableQueryLog();
        PostStringyKey::retrieved(fn ($model) => $_SERVER['destroy']['retrieved'][] = $model->my_id);
        PostStringyKey::deleting(fn ($model) => $_SERVER['destroy']['deleting'][] = $model->my_id);
        PostStringyKey::deleted(fn ($model) => $_SERVER['destroy']['deleted'][] = $model->my_id);

        $_SERVER['destroy'] = [];
        PostStringyKey::destroy(1, 2, 3, 4);

        $this->assertEquals([1, 2], $_SERVER['destroy']['retrieved']);
        $this->assertEquals([1, 2], $_SERVER['destroy']['deleting']);
        $this->assertEquals([1, 2], $_SERVER['destroy']['deleted']);

        $logs = PostStringyKey::query()->getConnection()->getQueryLog();

        $this->assertEquals(0, PostStringyKey::query()->count());

        $this->assertStringStartsWith('select * from "my_posts" where "my_id" in (', str_replace(['`', '[', ']'], '"', $logs[0]['query']));

        $this->assertStringStartsWith('delete from "my_posts" where "my_id" = ', str_replace(['`', '[', ']'], '"', $logs[1]['query']));
        $this->assertEquals([1], $logs[1]['bindings']);

        $this->assertStringStartsWith('delete from "my_posts" where "my_id" = ', str_replace(['`', '[', ']'], '"', $logs[2]['query']));
        $this->assertEquals([2], $logs[2]['bindings']);

        // Total of 3 queries.
        $this->assertCount(3, $logs);

        PostStringyKey::reguard();
        unset($_SERVER['destroy']);
        Schema::drop('my_posts');
    }
}

class Comment extends Model
{
    protected ?string $table = 'comments';

    protected array $fillable = ['post_id'];
}

class Role extends Model
{
    use SoftDeletes;

    protected ?string $table = 'roles';

    protected array $guarded = [];
}

class RoleObserver
{
    public static ?Model $model = null;

    public function forceDeleted(Model $model): void
    {
        static::$model = $model;
    }
}
