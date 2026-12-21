<?php

declare(strict_types=1);

namespace App;

use Hypervel\Database\Eloquent\Model;

class MemberWithJsonCasts extends Model
{
    protected ?string $table = 'users';

    protected array $casts = [
        'payload' => 'array',
        'extra' => 'array',
        'PAYLOAD' => 'array',
        'EXTRA' => 'array',
    ];
}
