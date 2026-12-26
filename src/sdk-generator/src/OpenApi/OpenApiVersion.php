<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;

use function preg_match;

enum OpenApiVersion: string
{
    case Swagger20 = '2.0';
    case OpenApi30 = '3.0';
    case OpenApi31 = '3.1';
    case OpenApi32 = '3.2';

    /**
     * Read the specification feature line independently of the provider version.
     */
    public static function fromDocument(SourceNode $root): self
    {
        $swagger = $root->get('swagger');
        $openapi = $root->get('openapi');

        if ($root->kind !== SourceKind::Object || ($swagger === null && $openapi === null) || ($swagger !== null && $openapi !== null)) {
            throw new InvalidOpenApiException('An OpenAPI document must declare exactly one swagger or openapi version.', $root->location);
        }

        if ($swagger !== null) {
            if ($swagger->value !== '2.0') {
                throw new InvalidOpenApiException('Only swagger version 2.0 is supported.', $swagger->location);
            }

            return self::Swagger20;
        }

        if ($openapi->kind !== SourceKind::String || ! preg_match('/\A3\.([012])\.[0-9]+\z/', $openapi->string(), $matches)) {
            throw new InvalidOpenApiException('Supported openapi feature lines are 3.0, 3.1 and 3.2.', $openapi->location);
        }

        $version = self::from('3.' . $matches[1]);

        if ($version === self::OpenApi32 && ($self = $root->get('$self')) !== null) {
            throw new InvalidOpenApiException('OpenAPI 3.2 $self is not supported.', $self->location);
        }

        return $version;
    }

    /**
     * Determine whether schema identifiers can change reference resolution.
     */
    public function hasSchemaIdentifiers(): bool
    {
        return $this === self::OpenApi31 || $this === self::OpenApi32;
    }
}
