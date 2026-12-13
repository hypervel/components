<?php

declare(strict_types=1);

namespace ModuleModelProperties;

use Carbon\CarbonImmutable;
use Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Models\Invoice;
use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post;
use Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Models\Report;

use function PHPStan\Testing\assertType;

function test(Post $post, Invoice $invoice, Report $report): void
{
    assertType('int', $post->id);
    assertType('string', $post->title);
    assertType('string|null', $post->published_at);
    assertType(CarbonImmutable::class . '|null', $post->created_at);

    assertType('int', $invoice->id);
    assertType('string', $invoice->number);

    assertType('int', $report->id);
    assertType('string', $report->name);
}
