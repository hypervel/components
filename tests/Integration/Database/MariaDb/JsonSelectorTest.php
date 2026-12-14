<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\MariaDb;

use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function json_decode;

#[RequiresPhpExtension('pdo_mysql')]
class JsonSelectorTest extends MariaDbTestCase
{
    /**
     * Define the test schema and seed rows.
     */
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('json_selector', function (Blueprint $table): void {
            $table->id();
            $table->json('data');
            $table->string('virtual_options')->nullable()->virtualAsJson('data->options');
            $table->string('stored_tags')->nullable()->storedAsJson('data->tags');
        });

        DB::table('json_selector')->insert([
            ['data' => '{"options":{"theme":"dark"},"tags":["a","b"],"name":"Taylor 🔨"}'],
            ['data' => '{"name":"Jess"}'],
        ]);
    }

    /**
     * Drop the test schema.
     */
    protected function destroyDatabaseMigrations(): void
    {
        Schema::dropIfExists('json_selector');
    }

    public function testSelectingObjectsAndArrays(): void
    {
        $row = DB::table('json_selector')->select('data->options as options', 'data->tags as tags', 'data->name as name')->where('id', 1)->first();

        $this->assertSame(['theme' => 'dark'], json_decode($row->options, true));
        $this->assertSame(['a', 'b'], json_decode($row->tags, true));
        $this->assertSame('Taylor 🔨', $row->name);
    }

    public function testGeneratedJsonColumnsReturnObjectsAndArrays(): void
    {
        $first = DB::table('json_selector')->select('virtual_options', 'stored_tags')->where('id', 1)->first();
        $second = DB::table('json_selector')->select('virtual_options', 'stored_tags')->where('id', 2)->first();

        $this->assertSame(['theme' => 'dark'], json_decode($first->virtual_options, true));
        $this->assertSame(['a', 'b'], json_decode($first->stored_tags, true));
        $this->assertNull($second->virtual_options);
        $this->assertNull($second->stored_tags);
    }

    public function testMissingPathsAreNull(): void
    {
        $this->assertNull(DB::table('json_selector')->where('id', 2)->value('data->options'));
    }

    public function testFilteringOnArrays(): void
    {
        $this->assertSame([1], DB::table('json_selector')->where('data->tags', '["a","b"]')->pluck('id')->all());
    }
}
