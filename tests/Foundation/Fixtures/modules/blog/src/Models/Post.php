<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models;

use Hypervel\Database\Eloquent\Factories\HasFactory;
use Hypervel\Database\Eloquent\Model;

class Post extends Model
{
    use HasFactory;

    protected ?string $table = 'blog_posts';

    protected array $guarded = [];
}
