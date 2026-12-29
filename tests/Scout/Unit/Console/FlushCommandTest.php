<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit\Console;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Scout;
use Hypervel\Tests\Scout\Fixtures\Models\SearchableModel;
use Hypervel\Tests\Scout\TestCase;

class FlushCommandTest extends TestCase
{
    public function testFlushCommandExplicitlyForcesTheModelFlush(): void
    {
        $guarded = false;
        Scout::guardModelFlushUsing(function (Model $model, Engine $engine, bool $force) use (&$guarded): void {
            $this->assertInstanceOf(SearchableModel::class, $model);
            $this->assertTrue($force);
            $guarded = true;
        });

        $this->artisan('scout:flush', ['model' => SearchableModel::class])
            ->assertOutputContains('Requested a flush for')
            ->assertSuccessful();

        $this->assertTrue($guarded);
    }
}
