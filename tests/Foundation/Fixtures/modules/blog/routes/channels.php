<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Broadcast;

Broadcast::channel('blog.posts.{id}', fn () => true);
