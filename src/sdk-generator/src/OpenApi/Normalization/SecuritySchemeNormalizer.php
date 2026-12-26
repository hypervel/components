<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OAuthFlow;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityScheme;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\SourceUri;
use InvalidArgumentException;

use function in_array;
use function ksort;
use function preg_match;
use function str_starts_with;
use function strtolower;

class SecuritySchemeNormalizer
{
    /**
     * Normalize a consumed scheme without loading unused security declarations.
     */
    public function normalize(string $name, SourceTarget $source, ReferenceResolver $references): SecurityScheme
    {
        $target = $source;
        $visited = [];
        $description = null;

        while (true) {
            $this->requireObject($target, 'A security scheme must be an object.');

            if (isset($visited[$target->address->key()])) {
                throw new InvalidOpenApiException('Cyclic security scheme reference.', $target->node->location);
            }

            $visited[$target->address->key()] = true;
            $reference = $target->get('$ref');
            $version = $references->version($target);

            if ($reference === null || $version === OpenApiVersion::Swagger20) {
                break;
            }

            if (in_array($version, [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
                $description ??= $this->stringTarget($target, 'description')?->node->string();
                $this->stringTarget($target, 'summary');
            }

            $target = $references->resolve($reference, ReferenceKind::SecurityScheme);
        }

        $typeTarget = $this->stringTarget($target, 'type', required: true);
        $type = $typeTarget->node->string();
        $allowed = match ($version) {
            OpenApiVersion::Swagger20 => ['basic', 'apiKey', 'oauth2'],
            OpenApiVersion::OpenApi30 => ['http', 'apiKey', 'oauth2', 'openIdConnect'],
            default => ['http', 'apiKey', 'oauth2', 'openIdConnect', 'mutualTLS'],
        };

        if (! in_array($type, $allowed, true)) {
            throw new InvalidOpenApiException("Unsupported security scheme type [{$type}].", $typeTarget->node->location);
        }

        $declaredDescription = $this->stringTarget($target, 'description')?->node->string();
        $parameter = null;
        $location = null;
        $httpScheme = null;
        $bearerFormat = null;
        $flows = [];
        $openIdConnectUrl = null;

        if ($type === 'apiKey') {
            $nameTarget = $this->stringTarget($target, 'name', required: true);
            $parameter = $nameTarget->node->string();
            $locationTarget = $this->stringTarget($target, 'in', required: true);
            $location = $locationTarget->node->string();
            $locations = $version === OpenApiVersion::Swagger20 ? ['header', 'query'] : ['header', 'query', 'cookie'];

            if (! in_array($location, $locations, true)) {
                throw new InvalidOpenApiException("Invalid API-key location [{$location}].", $locationTarget->node->location);
            }

            if ($parameter === '' || ($location !== 'query' && ! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $parameter))) {
                throw new InvalidOpenApiException('An API-key name must be non-empty and use valid header or cookie token syntax for that location.', $nameTarget->node->location);
            }
        } elseif ($type === 'http' || $type === 'basic') {
            $httpScheme = 'basic';

            if ($type !== 'basic') {
                $schemeTarget = $this->stringTarget($target, 'scheme', required: true);
                $httpScheme = strtolower($schemeTarget->node->string());

                if (! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $httpScheme)) {
                    throw new InvalidOpenApiException('An HTTP authentication scheme must be a token.', $schemeTarget->node->location);
                }
            }

            $type = 'http';

            if ($httpScheme === 'bearer') {
                $bearerFormat = $this->stringTarget($target, 'bearerFormat')?->node->string();
            }
        } elseif ($type === 'oauth2') {
            $flows = $this->flows($target, $version);
        } elseif ($type === 'openIdConnect') {
            $openIdConnectUrl = $this->url($target, 'openIdConnectUrl', required: true);
        }

        return new SecurityScheme(
            $name,
            $type,
            $description ?? $declaredDescription,
            $parameter,
            $location,
            $httpScheme,
            $bearerFormat,
            $flows,
            $openIdConnectUrl,
            $source,
            $target,
        );
    }

    /**
     * Normalize Swagger flow names and retain unsupported acquisition metadata.
     *
     * @return array<string, OAuthFlow>
     */
    private function flows(SourceTarget $target, OpenApiVersion $version): array
    {
        if ($version === OpenApiVersion::Swagger20) {
            $flowTarget = $this->stringTarget($target, 'flow', required: true);
            $flow = $flowTarget->node->string();
            $name = match ($flow) {
                'implicit' => 'implicit',
                'password' => 'password',
                'application' => 'clientCredentials',
                'accessCode' => 'authorizationCode',
                default => throw new InvalidOpenApiException("Unsupported OAuth flow [{$flow}].", $flowTarget->node->location),
            };

            return [$name => $this->flow($name, $target, refresh: false)];
        }

        $container = $target->get('flows');

        if ($container === null) {
            throw new InvalidOpenApiException('An OAuth scheme must declare a flows object.', $target->node->location->child('flows'));
        }

        $this->requireObject($container, 'OAuth flows must be an object.');
        $flows = [];

        foreach ($container->node->members() as $name => $node) {
            if (str_starts_with((string) $name, 'x-')) {
                continue;
            }

            if (! in_array($name, ['implicit', 'password', 'clientCredentials', 'authorizationCode'], true)) {
                throw new InvalidOpenApiException("Unsupported OAuth flow [{$name}].", $node->location);
            }

            $flows[$name] = $this->flow($name, new SourceTarget($node, $container->address->child($name)));
        }

        ksort($flows, SORT_STRING);

        return $flows;
    }

    /**
     * Read a flow's declared URLs and available scope descriptions.
     *
     * @param 'authorizationCode'|'clientCredentials'|'implicit'|'password' $name
     */
    private function flow(string $name, SourceTarget $target, bool $refresh = true): OAuthFlow
    {
        $this->requireObject($target, 'An OAuth flow must be an object.');
        $authorizationUrl = in_array($name, ['implicit', 'authorizationCode'], true)
            ? $this->url($target, 'authorizationUrl', required: true)
            : null;
        $tokenUrl = $name !== 'implicit' ? $this->url($target, 'tokenUrl', required: true) : null;
        $refreshUrl = $refresh ? $this->url($target, 'refreshUrl') : null;
        $scopes = $target->get('scopes');

        if ($scopes === null) {
            throw new InvalidOpenApiException('An OAuth flow must declare a scopes object.', $target->node->location->child('scopes'));
        }

        $this->requireObject($scopes, 'OAuth scopes must be an object of descriptions.');
        $descriptions = [];

        foreach ($scopes->node->members() as $scope => $node) {
            if ($node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException('An OAuth scope description must be a string.', $node->location);
            }

            $descriptions[$scope] = $node->string();
        }

        ksort($descriptions, SORT_STRING);

        return new OAuthFlow($name, $authorizationUrl, $tokenUrl, $refreshUrl, $descriptions, $target);
    }

    /**
     * Validate a URL reference without resolving it against a source file URI.
     */
    private function url(SourceTarget $target, string $field, bool $required = false): ?string
    {
        $valueTarget = $this->stringTarget($target, $field, $required);

        if ($valueTarget === null) {
            return null;
        }

        $value = $valueTarget->node->string();

        try {
            $uri = SourceUri::parse($value, 'An authentication URL must use valid URI escaping.');

            if ($uri->getScheme() !== '' && (! in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || $uri->getHost() === '')) {
                throw new InvalidArgumentException('An absolute authentication URL must use HTTP or HTTPS and include a host.');
            }
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $valueTarget->node->location, previous: $exception);
        }

        return $value;
    }

    /**
     * Read a consumed string field with its source-located failure.
     *
     * @return ($required is true ? SourceTarget : null|SourceTarget)
     */
    private function stringTarget(SourceTarget $target, string $field, bool $required = false): ?SourceTarget
    {
        $value = $target->get($field);

        if ($value === null && ! $required) {
            return null;
        }

        if ($value?->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Security field [{$field}] must be a string.", $value?->node->location ?? $target->node->location->child($field));
        }

        return $value;
    }

    /**
     * Require an object at a consumed security position.
     */
    private function requireObject(SourceTarget $target, string $message): void
    {
        if ($target->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException($message, $target->node->location);
        }
    }
}
