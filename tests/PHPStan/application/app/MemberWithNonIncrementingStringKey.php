<?php

namespace App;

use Hypervel\Database\Eloquent\Model;

class MemberWithNonIncrementingStringKey extends Model
{
    protected string $keyType = 'string';

    public bool $incrementing = false;
}
