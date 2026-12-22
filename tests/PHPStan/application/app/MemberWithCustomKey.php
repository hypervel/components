<?php

namespace App;

use Hypervel\Database\Eloquent\Model;

class MemberWithCustomKey extends Model
{
    protected ?string $table = 'users';

    protected ?string $primaryKey = 'uuid';

    protected string $keyType = 'string';
}
