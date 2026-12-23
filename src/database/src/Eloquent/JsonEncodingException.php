<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent;

use Hypervel\Http\Resources\Json\JsonResource;
use RuntimeException;

use function Hypervel\Support\enum_value;

class JsonEncodingException extends RuntimeException
{
    /**
     * Create a new JSON encoding exception for the model.
     */
    public static function forModel(Model $model, string $message): static
    {
        return new static('Error encoding model [' . $model::class . '] with ID [' . enum_value($model->getKey()) . '] to JSON: ' . $message);
    }

    /**
     * Create a new JSON encoding exception for the resource.
     *
     * @param JsonResource $resource
     */
    public static function forResource(object $resource, string $message): static
    {
        $model = $resource->resource;

        if ($model instanceof Model) {
            return new static('Error encoding resource [' . $resource::class . '] with model [' . $model::class . '] with ID [' . enum_value($model->getKey()) . '] to JSON: ' . $message);
        }

        return new static('Error encoding resource [' . $resource::class . '] to JSON: ' . $message);
    }

    /**
     * Create a new JSON encoding exception for an attribute.
     */
    public static function forAttribute(Model $model, mixed $key, string $message): static
    {
        $class = $model::class;

        return new static("Unable to encode attribute [{$key}] for model [{$class}] to JSON: {$message}.");
    }
}
