<?php

declare(strict_types=1);

namespace Modules\Blog\Tests\Feature;

use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Modules;
use Modules\Blog\Models\Post;
use Tests\TestCase;

class BlogModuleTest extends TestCase
{
    use RefreshDatabase;

    public function testBlogModuleLoadsConfigViewsRoutesAndMigrations(): void
    {
        $this->assertTrue(Modules::isEnabled('blog'));
        $this->assertSame('Overridden Blog', Config::string('blog.title'));
        $this->assertSame(15, Config::integer('blog.per_page'));

        $post = Post::create(['title' => 'First Post']);
        $this->assertSame('First Post', Post::findOrFail($post->id)->title);

        $this->get('/blog')
            ->assertOk()
            ->assertSee('<h1>Overridden Blog</h1>', false);

        $this->get('/api/blog/posts')
            ->assertOk()
            ->assertExactJson([
                'title' => 'Overridden Blog',
                'per_page' => 15,
            ]);

        if (Config::boolean('blog.expect_isolated')) {
            $this->assertFalse(Modules::isEnabled('billing'));
            $this->assertSame(['blog'], $this->app->make('dogfood.boot_order'));
            $this->get('/billing')->assertNotFound();
        }
    }
}
