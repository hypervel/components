<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Models;

use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\MassPrunable;
use Hypervel\Database\Eloquent\Model;

class Report extends Model
{
    use MassPrunable;

    protected array $guarded = [];

    /**
     * Get the prunable model query.
     */
    public function prunable(): Builder
    {
        return static::where('name', 'expired');
    }
}
