<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MariaDb;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;

use function array_column;

class EloquentRefreshesReturningTest extends MariaDbTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('refreshes_returning_users', function (Blueprint $table): void {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('name')->storedAs("concat(first_name, ' ', last_name)");
            $table->integer('votes')->default(5);
        });
    }

    public function testRefreshedAttributesAreReturnedFromInsert(): void
    {
        DB::enableQueryLog();

        $user = RefreshesReturningUser::create(['first_name' => 'Taylor', 'last_name' => 'Otwell']);

        $this->assertSame(
            ['insert into `refreshes_returning_users` (`first_name`, `last_name`) values (?, ?) returning `id`, `name`, `votes`'],
            array_column(DB::getQueryLog(), 'query'),
        );
        $this->assertSame([
            'first_name' => 'Taylor',
            'last_name' => 'Otwell',
            'id' => 1,
            'name' => 'Taylor Otwell',
            'votes' => 5,
        ], $user->getAttributes());
        $this->assertSame([], $user->getDirty());

        $user->update(['first_name' => 'Abigail']);

        $this->assertSame('Abigail Otwell', $user->name);
        $this->assertSame([], $user->getDirty());
    }
}

class RefreshesReturningUser extends Model
{
    public bool $timestamps = false;

    protected ?string $table = 'refreshes_returning_users';

    protected array $guarded = [];

    protected array $refreshes = ['name', 'votes'];
}
