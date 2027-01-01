<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Tables;

use App\Account;
use App\User;
use Hypervel\Database\Capsule\Manager as CapsuleManager;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;

class AppQueriesModuleTables
{
    /**
     * @param EloquentBuilder<User> $eloquent
     * @param HasMany<Account, User> $relation
     */
    public function queryTables(
        ConnectionInterface $connection,
        DatabaseManager $database,
        QueryBuilder $query,
        EloquentBuilder $eloquent,
        HasMany $relation,
        string $dynamicTable,
    ): void {
        // Reported across connection, manager, facade, capsule, query builder, eloquent builder, relation, and model.
        DB::table('blog_posts');
        DB::table(as: 'p', table: 'blog_posts');
        $connection->table('blog_posts as p');
        $database->table('billing_invoices AS inv');
        CapsuleManager::table('reports');
        $query->from('blog_posts');
        $query->join('blog_posts', 'blog_posts.id', '=', 'users.id');
        $query->joinWhere('blog_posts', 'blog_posts.id', '=', 1);
        $query->leftJoin('blog_posts', 'blog_posts.id', '=', 'users.id');
        $query->leftJoinWhere('blog_posts', 'blog_posts.id', '=', 1);
        $query->rightJoin('blog_posts', 'blog_posts.id', '=', 'users.id');
        $query->rightJoinWhere('blog_posts', 'blog_posts.id', '=', 1);
        $query->crossJoin('blog_posts');
        $query->straightJoin('blog_posts', 'blog_posts.id', '=', 'users.id');
        $query->straightJoinWhere('blog_posts', 'blog_posts.id', '=', 1);
        $eloquent->join('billing_invoices', 'billing_invoices.id', '=', 'users.id');
        $relation->leftJoin('reports', 'reports.id', '=', 'accounts.id');
        User::from('blog_posts');
        User::join('billing_invoices', 'billing_invoices.id', '=', 'users.id');
        $eloquent->first()?->getConnection()->table('blog_posts');

        // Allowed / skipped cases.
        DB::table('main.blog_posts');
        DB::table(DB::raw('blog_posts'));
        DB::table(static fn (QueryBuilder $sub): QueryBuilder => $sub->where('id', 1));
        DB::table($dynamicTable);
        DB::table('migrations');
        DB::table('users');
        DB::table('unknown_table');
        Schema::table('blog_posts', static function (Blueprint $table): void {
            $table->string('slug');
        });
    }
}
