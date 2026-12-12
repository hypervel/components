<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Database\Seeders;

use Hypervel\Database\Seeder;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the module's database tables.
     */
    public function run(): void
    {
        Post::factory()->create(['title' => 'Seeded post']);
    }
}
