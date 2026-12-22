<?php

namespace App\Shapes;

use Database\Factories\Shapes\TriangleFactory;
use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;

class Triangle extends Model
{
    /** @use HasFactory<TriangleFactory> */
    use HasFactory;

    /**
     * Create a new factory instance for the model and its subclasses.
     */
    protected static function newFactory(): TriangleFactory
    {
        return TriangleFactory::new();
    }
}
