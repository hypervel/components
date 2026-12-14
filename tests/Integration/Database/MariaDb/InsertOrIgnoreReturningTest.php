<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MariaDb;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

#[RequiresPhpExtension('pdo_mysql')]
class InsertOrIgnoreReturningTest extends MariaDbTestCase
{
    /**
     * Define the test schema.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->string('name');
        });
    }

    /**
     * Drop the test schema.
     */
    protected function destroyDatabaseMigrations(): void
    {
        Schema::drop('users');
    }

    public function testInsertOrIgnoreReturningOnlyReturnsInsertedRows(): void
    {
        DB::table('users')->insert(['email' => 'taylor@hypervel.com', 'name' => 'Taylor']);

        $result = DB::table('users')->insertOrIgnoreReturning([
            ['email' => 'taylor@hypervel.com', 'name' => 'Duplicate'],
            ['email' => 'jess@hypervel.com', 'name' => 'Jess'],
        ], ['id', 'email']);

        $this->assertCount(1, $result);
        $this->assertSame('jess@hypervel.com', $result->first()->email);
        $this->assertSame(DB::table('users')->where('email', 'jess@hypervel.com')->value('id'), $result->first()->id);
        $this->assertSame('Taylor', DB::table('users')->where('email', 'taylor@hypervel.com')->value('name'));
    }

    public function testInsertOrIgnoreReturningReturnsEmptyCollectionWhenAllRowsAreIgnored(): void
    {
        DB::table('users')->insert(['email' => 'taylor@hypervel.com', 'name' => 'Taylor']);

        $result = DB::table('users')->insertOrIgnoreReturning(['email' => 'taylor@hypervel.com', 'name' => 'Duplicate']);

        $this->assertTrue($result->isEmpty());
        $this->assertSame(1, DB::table('users')->count());
    }
}
