<?php

namespace App;

use Hypervel\Database\Eloquent\Model;

class MemberWithoutTimestamps extends Model
{
    protected ?string $table = 'users';

    public bool $timestamps = false;
}
