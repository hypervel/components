<?php

namespace App\Casts;

enum BasicEnumeration
{
    // PHPStan treats a caseless enum as having no possible values.
    case Basic;
}
