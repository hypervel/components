<?php

declare(strict_types=1);

namespace Modules\Blog\Models;

use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Model;

#[Table('blog_posts')]
#[Unguarded]
class Post extends Model
{
}
