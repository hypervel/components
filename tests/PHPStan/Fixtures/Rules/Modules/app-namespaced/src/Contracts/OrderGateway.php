<?php

declare(strict_types=1);

namespace App\Modules\Orders\Contracts;

class OrderGateway
{
    public static function create(): static
    {
        return new static;
    }
}
