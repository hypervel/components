<?php

declare(strict_types=1);

namespace Modules\Billing\Tests\Feature;

use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\Modules;
use Modules\Billing\Models\Invoice;
use Tests\TestCase;

class BillingModuleTest extends TestCase
{
    use RefreshDatabase;

    public function testBillingModuleBootsAfterBlogAndLoadsRoutesAndMigrations(): void
    {
        $this->assertTrue(Modules::isEnabled('blog'));
        $this->assertTrue(Modules::isEnabled('billing'));
        $this->assertSame(['blog', 'billing'], $this->app->make('dogfood.boot_order'));

        $invoice = Invoice::create(['number' => 'INV-001']);
        $this->assertSame('INV-001', Invoice::findOrFail($invoice->id)->number);

        $this->get('/billing')
            ->assertOk()
            ->assertContent('blog-posts:USD');
    }
}
