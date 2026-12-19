<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Http\Resources\JsonApi\Fixtures;

use Hypervel\Database\Eloquent\Collection;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Override;

class GuestPostResource extends JsonApiResource
{
    #[Override]
    public function toType(Request $request): string
    {
        return 'posts';
    }

    #[Override]
    public function toRelationships(Request $request): array
    {
        return [
            'comments' => fn () => $request->user() !== null
                ? AttributelessCommentResource::collection($this->comments)
                : new Collection,
        ];
    }
}
