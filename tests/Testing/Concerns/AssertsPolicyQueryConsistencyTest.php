<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Concerns\AssertsPolicyQueryConsistencyTest;

use Hypervel\Auth\AuthManager;
use Hypervel\Contracts\Auth\Access\Gate as GateContract;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseMigrations;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\Concerns\AssertsPolicyQueryConsistency;
use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;
use PHPUnit\Framework\AssertionFailedError;
use stdClass;

class AssertsPolicyQueryConsistencyTest extends TestCase
{
    use AssertsPolicyQueryConsistency;
    use DatabaseMigrations;

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('consistency_posts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('author_id');
        });

        Schema::create('consistency_post_collaborators', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('user_id');
        });

        Schema::create('consistency_string_posts', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedInteger('author_id');
        });

        DB::table('consistency_posts')->insert([
            ['author_id' => 1],
            ['author_id' => 1],
            ['author_id' => 1],
            ['author_id' => 2],
            ['author_id' => 2],
        ]);

        DB::table('consistency_post_collaborators')->insert([
            [
                'post_id' => 4,
                'user_id' => 1,
            ],
        ]);

        DB::table('consistency_string_posts')->insert([
            ['id' => 'charlie', 'author_id' => 1],
            ['id' => 'alpha', 'author_id' => 2],
            ['id' => 'bravo', 'author_id' => 1],
        ]);
    }

    protected function gate(): GateContract
    {
        return $this->app->make(GateContract::class);
    }

    /** @param class-string $policy */
    protected function registerPolicy(string $policy): void
    {
        $this->gate()->policy(ConsistencyPost::class, $policy);
    }

    protected function setCurrentUser(?stdClass $user): void
    {
        /** @var AuthManager $auth */
        $auth = $this->app->make('auth');
        $auth->resolveUsersUsing(fn () => $user);
    }

    protected function user(int $id, bool $isAdministrator = false): stdClass
    {
        return (object) ['id' => $id, 'is_admin' => $isAdministrator];
    }

    public function testWhereCanMatchesSelectOnlyPolicyForOwner(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);
        $user = $this->user(1);

        $posts = ConsistencyPost::all();

        $this->assertWhereCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            $posts,
            $user,
        );
    }

    public function testWhereCanMatchesSelectOnlyPolicyForAdministrator(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);
        $user = $this->user(99, true);

        $posts = ConsistencyPost::all();

        $this->assertWhereCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            $posts,
            $user,
        );
    }

    public function testWithCanMatchesScopeOnlyPolicyForCurrentUser(): void
    {
        $this->registerPolicy(ScopeOnlyConsistencyPostPolicy::class);
        $this->setCurrentUser($this->user(2));

        $posts = ConsistencyPost::all();

        $this->assertWithCanMatchesPolicy(
            ConsistencyAbility::Edit,
            ConsistencyPost::query(),
            $posts,
        );
    }

    public function testWithCanMatchesScopeOnlyPolicyForAdministrator(): void
    {
        $this->registerPolicy(ScopeOnlyConsistencyPostPolicy::class);
        $user = $this->user(99, true);

        $posts = ConsistencyPost::all();

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            $posts,
            $user,
        );
    }

    public function testWhereCanMatchesPolicyWithBaseQueryConstraints(): void
    {
        $this->registerPolicy(ScopeOnlyConsistencyPostPolicy::class);
        $user = $this->user(1);

        $baseQuery = ConsistencyPost::where('id', '>=', 2);
        $posts = $baseQuery->get();

        $this->assertWhereCanMatchesPolicy(
            'edit',
            $baseQuery,
            $posts,
            $user,
        );
    }

    public function testWhereCanMatchesPolicyWithJoiningScope(): void
    {
        $this->registerPolicy(JoiningScopeConsistencyPostPolicy::class);
        $user = $this->user(1);

        $posts = ConsistencyPost::all();

        $this->assertWhereCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            $posts,
            $user,
        );
    }

    public function testWithCanMatchesPolicyWithCustomColumnName(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);
        $user = $this->user(1);

        $posts = ConsistencyPost::all();

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            $posts,
            $user,
            'is_editable',
        );
    }

    public function testWithCanMatchesPolicyRegardlessOfIntegerKeyOrder(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);
        $user = $this->user(1);

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyPost::query()->orderBy('id'),
            ConsistencyPost::query()->orderByDesc('id')->get(),
            $user,
        );
    }

    public function testWithCanMatchesPolicyForEnumKeys(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);
        $query = ConsistencyPost::query()->whereKey([1, 2])->withCasts(['id' => IntegerStatus::class]);

        $this->assertWithCanMatchesPolicy('edit', $query, $query->get(), $this->user(1));
    }

    public function testWithCanMatchesPolicyRegardlessOfStringKeyOrder(): void
    {
        $this->gate()->policy(ConsistencyStringPost::class, SelectOnlyConsistencyStringPostPolicy::class);
        $user = $this->user(1);

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyStringPost::query()->orderBy('id'),
            ConsistencyStringPost::query()->orderByDesc('id')->get(),
            $user,
        );
    }

    public function testWithCanAssertionFailsForDifferentPerRowResults(): void
    {
        $this->registerPolicy(MismatchingConsistencyPostPolicy::class);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Policy [edit] and withCan() returned different per-row results.');

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            ConsistencyPost::all(),
            $this->user(1),
        );
    }

    public function testWhereCanAssertionFailsOnEmptyCollection(): void
    {
        $this->registerPolicy(ScopeOnlyConsistencyPostPolicy::class);

        $this->expectException(AssertionFailedError::class);

        $this->assertWhereCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            collect(),
            $this->user(1),
        );
    }

    public function testWithCanAssertionFailsOnEmptyCollection(): void
    {
        $this->registerPolicy(SelectOnlyConsistencyPostPolicy::class);

        $this->expectException(AssertionFailedError::class);

        $this->assertWithCanMatchesPolicy(
            'edit',
            ConsistencyPost::query(),
            collect(),
            $this->user(1),
        );
    }
}

enum ConsistencyAbility: string
{
    case Edit = 'edit';
}

class ConsistencyPost extends Model
{
    protected ?string $table = 'consistency_posts';

    public bool $timestamps = false;
}

class ConsistencyStringPost extends Model
{
    protected ?string $table = 'consistency_string_posts';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;
}

class ScopeOnlyConsistencyPostPolicy
{
    public function edit(stdClass $user, ConsistencyPost $post): bool
    {
        return $user->is_admin || $post->author_id === $user->id;
    }

    public function editScope(stdClass $user, Builder $query): Builder
    {
        if ($user->is_admin) {
            return $query;
        }

        return $query->where($query->qualifyColumn('author_id'), $user->id);
    }
}

class JoiningScopeConsistencyPostPolicy
{
    public function edit(stdClass $user, ConsistencyPost $post): bool
    {
        return $user->id === 1 && $post->getKey() === 4;
    }

    public function editScope(stdClass $user, Builder $query): Builder
    {
        return $query
            ->join(
                'consistency_post_collaborators',
                'consistency_post_collaborators.post_id',
                '=',
                $query->qualifyColumn('id'),
            )
            ->where('consistency_post_collaborators.user_id', $user->id);
    }
}

class SelectOnlyConsistencyPostPolicy
{
    public function edit(stdClass $user, ConsistencyPost $post): bool
    {
        return $user->is_admin || $post->author_id === $user->id;
    }

    public function editSelect(stdClass $user, Builder $query): QueryBuilder
    {
        return $query->getQuery()->newQuery()->selectRaw(
            $user->is_admin
                ? 'true'
                : $query->qualifyColumn('author_id') . ' = ?',
            $user->is_admin ? [] : [$user->id],
        );
    }
}

class SelectOnlyConsistencyStringPostPolicy
{
    public function edit(stdClass $user, ConsistencyStringPost $post): bool
    {
        return $user->is_admin || $post->author_id === $user->id;
    }

    public function editSelect(stdClass $user, Builder $query): QueryBuilder
    {
        return $query->getQuery()->newQuery()->selectRaw(
            $user->is_admin
                ? 'true'
                : $query->qualifyColumn('author_id') . ' = ?',
            $user->is_admin ? [] : [$user->id],
        );
    }
}

class MismatchingConsistencyPostPolicy
{
    public function edit(stdClass $user, ConsistencyPost $post): bool
    {
        return true;
    }

    public function editSelect(stdClass $user, Builder $query): QueryBuilder
    {
        return $query->getQuery()->newQuery()->selectRaw('false');
    }
}
