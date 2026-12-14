<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog;

use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase as BaseTestCase;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;

use function base64_encode;
use function dirname;
use function str_repeat;

abstract class TestCase extends BaseTestCase
{
    protected Article $article;

    protected User $user;

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ActivityLogServiceProvider::class,
        ];
    }

    /**
     * Define the activity log test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'auth.defaults.guard' => 'web',
            'auth.guards.web' => [
                'driver' => 'session',
                'provider' => 'users',
            ],
            'auth.providers.users' => [
                'driver' => 'eloquent',
                'model' => User::class,
            ],
            'database.default' => 'sqlite',
            'database.connections.sqlite' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
            'database.connections.custom_connection_name' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
            ],
        ]);
    }

    /**
     * Prepare the activity log fixture database.
     */
    protected function setUpInCoroutine(): void
    {
        $this->setUpDatabase();
    }

    /**
     * Remove the activity log fixture database.
     */
    protected function tearDownInCoroutine(): void
    {
        ActivityBuffer::finalizeCurrent();

        Schema::dropIfExists('articles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('activity_log');
    }

    /**
     * Set up the activity log fixture database.
     */
    protected function setUpDatabase(): void
    {
        $this->migrateActivityLogTable();

        $this->createTables('users', 'articles');
        $this->seedModels(Article::class, User::class);
    }

    /**
     * Run the publish-only activity log migration.
     */
    protected function migrateActivityLogTable(): void
    {
        /** @var Migration $migration */
        $migration = require dirname(__DIR__, 2)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';

        $migration->up();
    }

    /**
     * Create fixture tables.
     */
    protected function createTables(string ...$tableNames): void
    {
        foreach ($tableNames as $tableName) {
            Schema::create($tableName, function (Blueprint $table) use ($tableName): void {
                $table->increments('id');
                $table->string('name')->nullable();
                $table->string('text')->nullable();
                $table->timestamps();
                $table->softDeletes();

                if ($tableName === 'articles') {
                    $table->integer('user_id')->unsigned()->nullable();
                    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                    $table->text('json')->nullable();
                    $table->string('interval')->nullable();
                    $table->decimal('price')->nullable();
                    $table->string('status')->nullable();
                }
            });
        }
    }

    /**
     * Seed fixture models.
     *
     * @param class-string<Model> ...$modelClasses
     */
    protected function seedModels(string ...$modelClasses): void
    {
        foreach ($modelClasses as $modelClass) {
            foreach ([1, 0] as $index) {
                $modelClass::create(['name' => "name {$index}"]);
            }
        }
    }

    /**
     * Get the most recently created activity.
     */
    public function getLastActivity(): ?Activity
    {
        $activity = new Activity;

        return $activity->newQuery()
            ->orderByDesc($activity->getKeyName())
            ->first();
    }

    /**
     * Get the most recently created activity or fail.
     */
    protected function lastActivity(): Activity
    {
        $activity = $this->getLastActivity();

        $this->assertNotNull($activity);

        return $activity;
    }

    /**
     * Create an article using the active test fixture class.
     */
    public function createArticle(): Article
    {
        $article = new $this->article;
        $article->setAttribute('name', 'my name');
        $article->save();

        return $article;
    }

    /**
     * Authenticate a new fixture user.
     */
    public function loginWithFakeUser(): User
    {
        $user = new $this->user;

        $this->be($user);

        return $user;
    }
}
