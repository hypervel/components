<?php

declare(strict_types=1);

namespace Hypervel\Sanctum;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use JsonException;
use SensitiveParameter;
use Stringable;

use function json_encode;

class NewAccessToken implements Stringable, Arrayable, Jsonable
{
    /**
     * Create a new access token result.
     */
    public function __construct(
        public PersonalAccessToken $accessToken,
        #[SensitiveParameter]
        public string $plainTextToken
    ) {
    }

    /**
     * Get the instance as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'accessToken' => $this->accessToken,
            'plainTextToken' => $this->plainTextToken,
        ];
    }

    /**
     * Convert the object to its JSON representation.
     *
     * @throws JsonException
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    /**
     * Convert the object to its string representation.
     */
    public function __toString(): string
    {
        return $this->toJson();
    }
}
