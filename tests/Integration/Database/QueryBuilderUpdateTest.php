<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Database\Fixtures\Enums\StringStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function json_decode;
use function json_encode;

class QueryBuilderUpdateTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('example', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('title')->nullable();
            $table->string('status')->nullable();
            $table->integer('credits')->nullable();
            $table->json('payload')->nullable();
        });

        Schema::create('example_credits', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('example_id');
            $table->integer('credits');
        });
    }

    #[RequiresDatabase(['sqlite', 'pgsql'])]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testOffsetOnlyWritesPreserveTheExcludedRows(bool $delete): void
    {
        DB::table('example')->insert([
            ['name' => 'Keep', 'credits' => 30],
            ['name' => 'Last', 'credits' => 10],
            ['name' => 'Middle', 'credits' => 20],
        ]);

        $query = DB::table('example')->orderByDesc('credits')->offset(1);
        $this->assertSame(2, $delete ? $query->delete() : $query->update(['status' => 'changed']));
        $this->assertDatabaseHas('example', ['name' => 'Keep', 'status' => null]);

        if ($delete) {
            $this->assertSame(['Keep'], DB::table('example')->pluck('name')->all());
        } else {
            $this->assertSame(['Last', 'Middle'], DB::table('example')->where('status', 'changed')->orderBy('id')->pluck('name')->all());
        }
    }

    #[DataProvider('jsonValuesDataProvider')]
    #[RequiresDatabase(['sqlite', 'mysql', 'mariadb'])]
    public function testBasicUpdateForJson($column, $given, $expected): void
    {
        DB::table('example')->insert([
            ['name' => 'Taylor Otwell', 'title' => 'Mr.'],
        ]);

        DB::table('example')->update([
            $column => $given,
        ]);

        $this->assertDatabaseHas('example', [
            'name' => 'Taylor Otwell',
            'title' => 'Mr.',
            $column => $column === 'payload' ? $this->castAsJson($expected) : $expected,
        ]);
    }

    public static function jsonValuesDataProvider()
    {
        yield ['payload', ['Hypervel', 'Founder'], ['Hypervel', 'Founder']];
        yield ['payload', collect(['Hypervel', 'Founder']), ['Hypervel', 'Founder']];
        yield ['status', StringStatus::Draft, 'draft'];
    }

    #[RequiresDatabase(['sqlite', 'mysql', 'mariadb', 'pgsql'])]
    public function testUpdateJsonPathWithArray(): void
    {
        DB::table('example')->insert([
            ['name' => 'Taylor Otwell', 'payload' => json_encode(['tags' => [], 'active' => true])],
        ]);

        DB::table('example')->update([
            'payload->tags' => ['Hypervel', 'Founder'],
        ]);

        $this->assertSame(
            ['tags' => ['Hypervel', 'Founder'], 'active' => true],
            json_decode(DB::table('example')->value('payload'), true)
        );
    }

    #[RequiresDatabase(['sqlite', 'mysql', 'mariadb', 'pgsql'])]
    public function testUpdateJsonPathWithCollection(): void
    {
        DB::table('example')->insert([
            ['name' => 'Taylor Otwell', 'payload' => json_encode(['tags' => [], 'active' => true])],
        ]);

        DB::table('example')->update([
            'payload->tags' => collect(['Hypervel', 'Founder']),
        ]);

        $this->assertSame(
            ['tags' => ['Hypervel', 'Founder'], 'active' => true],
            json_decode(DB::table('example')->value('payload'), true)
        );
    }

    #[RequiresDatabase(['sqlite', 'mysql', 'mariadb'])]
    public function testSubqueryUpdate(): void
    {
        DB::table('example')->insert([
            ['name' => 'Taylor Otwell', 'title' => 'Mr.'],
            ['name' => 'Tim MacDonald', 'title' => 'Mr.'],
        ]);

        DB::table('example_credits')->insert([
            ['example_id' => 1, 'credits' => 10],
            ['example_id' => 1, 'credits' => 20],
        ]);

        $this->assertDatabaseHas('example', [
            'name' => 'Taylor Otwell',
            'title' => 'Mr.',
            'credits' => null,
        ]);

        $this->assertDatabaseHas('example', [
            'name' => 'Tim MacDonald',
            'title' => 'Mr.',
            'credits' => null,
        ]);

        DB::table('example')->update([
            'credits' => DB::table('example_credits')->selectRaw('sum(credits)')->whereColumn('example_credits.example_id', 'example.id'),
        ]);

        $this->assertDatabaseHas('example', [
            'name' => 'Taylor Otwell',
            'title' => 'Mr.',
            'credits' => 30,
        ]);

        $this->assertDatabaseHas('example', [
            'name' => 'Tim MacDonald',
            'title' => 'Mr.',
            'credits' => null,
        ]);
    }

    public function testUpdateWithOrderAndLimit(): void
    {
        DB::table('example')->insert([
            ['name' => 'A', 'credits' => 30],
            ['name' => 'B', 'credits' => 10],
            ['name' => 'C', 'credits' => 40],
            ['name' => 'D', 'credits' => 20],
        ]);

        DB::table('example')->orderBy('credits')->limit(2)->update(['title' => 'Low']);

        $this->assertSame(['B', 'D'], DB::table('example')->where('title', 'Low')->orderBy('name')->pluck('name')->all());
    }

    public function testDeleteWithOrderAndLimit(): void
    {
        DB::table('example')->insert([
            ['name' => 'A', 'credits' => 30],
            ['name' => 'B', 'credits' => 10],
            ['name' => 'C', 'credits' => 40],
            ['name' => 'D', 'credits' => 20],
        ]);

        DB::table('example')->orderBy('credits')->limit(2)->delete();

        $this->assertSame(['A', 'C'], DB::table('example')->orderBy('name')->pluck('name')->all());
    }
}
