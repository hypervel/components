<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Http\Resources\JsonApi\Fixtures;

use Hypervel\Http\Request;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Override;

class AttributelessPostResource extends JsonApiResource
{
    protected array $relationships = [
        'comments' => AttributelessCommentResource::class,
    ];

    #[Override]
    public function toType(Request $request): string
    {
        return 'posts';
    }
}
