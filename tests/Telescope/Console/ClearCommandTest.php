<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Console;

use Hypervel\Support\Facades\DB;
use Hypervel\Telescope\Database\Factories\EntryModelFactory;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Tests\Telescope\FeatureTestCase;

class ClearCommandTest extends FeatureTestCase
{
    public function testClearCommandWillDeleteAllEntries(): void
    {
        EntryModelFactory::new()->create();

        DB::table('telescope_monitoring')->insert([
            ['tag' => 'one'],
            ['tag' => 'two'],
        ]);

        $this->artisan('telescope:clear')->assertSuccessful();

        $this->assertSame(0, EntryModel::query()->count());
        $this->assertSame(0, DB::table('telescope_monitoring')->count());
    }
}
