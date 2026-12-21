<?php

declare(strict_types=1);

namespace Modules\Blog\Models;

use Hypervel\Database\Eloquent\Model;

class Post extends Model
{
    protected ?string $table = 'blog_posts';

    protected array $guarded = [];
}
