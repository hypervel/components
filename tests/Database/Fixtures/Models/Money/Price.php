<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Fixtures\Models\Money;

use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tests\Database\Fixtures\Factories\Money\PriceFactory;

class Price extends Model
{
    /** @use HasFactory<PriceFactory> */
    use HasFactory;

    protected ?string $table = 'prices';

    /**
     * Let the factory resolve its model by convention.
     */
    protected static function newFactory(): PriceFactory
    {
        return PriceFactory::new();
    }
}
