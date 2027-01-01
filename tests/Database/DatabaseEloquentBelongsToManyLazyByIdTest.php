<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentBelongsToManyLazyByIdTest;

use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Model as Eloquent;
use Hypervel\Database\Schema\Builder;
use Hypervel\Tests\TestCase;

class DatabaseEloquentBelongsToManyLazyByIdTest extends TestCase
{
    /**
     * Set up the database schema.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        $this->createSchema();
    }

    /**
     * Setup the database schema.
     */
    public function createSchema()
    {
        $this->schema()->create('users', function ($table) {
            $table->increments('id');
            $table->string('email')->unique();
        });

        $this->schema()->create('articles', function ($table) {
            $table->increments('aid');
            $table->string('title');
        });

        $this->schema()->create('article_user', function ($table) {
            $table->increments('aid');
            $table->integer('article_id')->unsigned();
            $table->foreign('article_id')->references('aid')->on('articles');
            $table->integer('user_id')->unsigned();
            $table->foreign('user_id')->references('id')->on('users');
        });
    }

    public function testBelongsToLazyById(): void
    {
        $this->seedData();

        $user = User::query()->first();
        $i = 0;

        $user->articles()->lazyById(1)->each(function ($model) use (&$i) {
            ++$i;
            $this->assertEquals($i, $model->aid);
        });

        $this->assertSame(3, $i);
    }

    public function testLazyPagesKeepPivotsWhenReusingTheRelation(): void
    {
        $this->seedData();

        $user = User::query()->first();
        $articles = $user->articles();
        $ids = [];
        foreach ($articles->lazyById(2) as $position => $model) {
            $this->assertSame($position + 1, $model->aid);
            $this->assertSame($model->aid, $model->pivot->article_id);
            $ids[] = $model->aid;
        }

        $this->assertSame([1, 2, 3], $ids);
        $this->assertSame(3, $articles->lazyByIdDesc(2)->first()->pivot->article_id);
        $this->assertSame([1, 2, 3], $articles->orderBy('articles.aid')->get()->pluck('pivot.article_id')->all());
    }

    /**
     * Tear down the database schema.
     */
    protected function tearDown(): void
    {
        $this->schema()->drop('users');
        $this->schema()->drop('articles');
        $this->schema()->drop('article_user');

        parent::tearDown();
    }

    /**
     * Helpers...
     */
    protected function seedData()
    {
        $user = User::create(['id' => 1, 'email' => 'taylorotwell@gmail.com']);
        Article::query()->insert([
            ['aid' => 1, 'title' => 'Another title'],
            ['aid' => 2, 'title' => 'Another title'],
            ['aid' => 3, 'title' => 'Another title'],
        ]);

        $user->articles()->sync([3, 1, 2]);
    }

    /**
     * Get a database connection instance.
     */
    protected function connection(): ConnectionInterface
    {
        return Eloquent::getConnectionResolver()->connection();
    }

    /**
     * Get a schema builder instance.
     */
    protected function schema(): Builder
    {
        return $this->connection()->getSchemaBuilder();
    }
}

class User extends Eloquent
{
    protected ?string $table = 'users';

    protected array $fillable = ['id', 'email'];

    public bool $timestamps = false;

    public function articles()
    {
        return $this->belongsToMany(Article::class, 'article_user', 'user_id', 'article_id');
    }
}

class Article extends Eloquent
{
    protected ?string $primaryKey = 'aid';

    protected ?string $table = 'articles';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;

    protected array $fillable = ['aid', 'title'];
}
