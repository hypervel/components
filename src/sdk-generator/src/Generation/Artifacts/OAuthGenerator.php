<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Hypervel\Saloon\Data\OAuthConfig;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Traits\OAuth2\AuthorizationCodeGrant;
use Hypervel\Saloon\Traits\OAuth2\ClientCredentialsBasicAuthGrant;
use Hypervel\Saloon\Traits\OAuth2\ClientCredentialsGrant;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\OAuthFlow;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledSecurityScheme;
use Hypervel\SdkGenerator\OpenApi\Model\Server;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Nette\PhpGenerator\PhpNamespace;
use SensitiveParameter;

use function array_any;
use function implode;

class OAuthGenerator
{
    /**
     * Share selected acquisition policies without retaining runtime credentials.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Generate an independent connector for each selected OAuth grant.
     *
     * @return list<GeneratedType>
     */
    public function generate(): array
    {
        $artifacts = [];

        foreach ($this->context->model->sources as $api) {
            foreach ($api->security as $scheme) {
                foreach ($scheme->flows as $flow) {
                    // A source with selected security helpers always has a normalized root server.
                    /** @var Server $server */
                    $server = $api->server;
                    $artifacts[] = $this->flow($scheme, $flow, $server);
                }
            }
        }

        return $artifacts;
    }

    /**
     * Render the selected Saloon trait and its immutable OAuth configuration.
     */
    private function flow(CompiledSecurityScheme $scheme, OAuthFlow $selected, Server $server): GeneratedType
    {
        $flow = $scheme->source->flows[$selected->value];
        $source = $flow->rawSource->node;
        $name = $this->context->names->resolve(
            ($scheme->name ?? $scheme->source->name) . ' ' . $selected->name . ' Connector',
            NameKind::ClassName,
            $source,
        );
        $namespace = new PhpNamespace($this->context->model->definition->package->namespace . '\OAuth');
        $class = $namespace->addClass($name)->setExtends(Connector::class);
        $connector = Imports::add($namespace, Connector::class);
        $configuration = Imports::add($namespace, OAuthConfig::class);
        Imports::add($namespace, SensitiveParameter::class);
        $class->addComment("@extends {$connector}<mixed>");
        $trait = match ($selected) {
            OAuthFlow::AuthorizationCode => AuthorizationCodeGrant::class,
            OAuthFlow::ClientCredentials => $scheme->basicClientCredentials ? ClientCredentialsBasicAuthGrant::class : ClientCredentialsGrant::class,
        };
        Imports::add($namespace, $trait);
        $class->addTrait($trait);

        $endpoints = ['tokenEndpoint' => $flow->tokenUrl];

        if ($selected === OAuthFlow::AuthorizationCode) {
            $endpoints['authorizeEndpoint'] = $flow->authorizationUrl;
            $endpoints['refreshEndpoint'] = $flow->refreshUrl;
        }

        $runtimeBase = $server->uri === null || array_any(
            $endpoints,
            static fn (?string $url): bool => $url !== null && (new Uri($url))->getScheme() === '',
        );

        $constructor = $class->addMethod('__construct')->addComment('Create the OAuth connector with runtime credentials.');
        $constructor->addPromotedParameter('clientId')->setPrivate()->setReadOnly()->setType('string');
        $constructor->addPromotedParameter('clientSecret')->setPrivate()->setReadOnly()->setType('string')->addAttribute(SensitiveParameter::class);

        if ($selected === OAuthFlow::AuthorizationCode) {
            $constructor->addPromotedParameter('redirectUri')->setPrivate()->setReadOnly()->setType('string');
        }

        if ($runtimeBase) {
            $baseUrl = $constructor->addPromotedParameter('baseUrl')->setPrivate()->setReadOnly()->setType('string');

            if ($server->uri !== null) {
                $baseUrl->setDefaultValue((string) $server->uri);
            }
        }

        $class->addMethod('resolveBaseUrl')->setReturnType('string')
            ->addComment('Resolve the server used by this OAuth flow.')
            ->setBody('return ' . ($runtimeBase ? '$this->baseUrl' : ValueRenderer::literal((string) $server->uri)) . ';');

        $values = ['clientId: $this->clientId', 'clientSecret: $this->clientSecret'];

        if ($selected === OAuthFlow::AuthorizationCode) {
            $values[] = 'redirectUri: $this->redirectUri';
        }

        foreach ($endpoints as $argument => $url) {
            if ($url === null) {
                continue;
            }

            $uri = new Uri($url);

            if ($uri->getScheme() !== '') {
                $expression = ValueRenderer::literal((string) $uri);
            } else {
                $resolver = Imports::add($namespace, UriResolver::class);
                $uriClass = Imports::add($namespace, Uri::class);
                $expression = "(string) {$resolver}::resolve(new {$uriClass}(\$this->baseUrl), new {$uriClass}(" . ValueRenderer::literal($url) . '))';
            }

            $values[] = $argument . ': ' . $expression;
        }

        $values[] = 'allowBaseUrlOverride: true';
        $class->addMethod('defaultOAuthConfig')->setProtected()->setReturnType(OAuthConfig::class)
            ->addComment('Define the OAuth endpoints without requesting default scopes.')
            ->setBody("return new {$configuration}(\n    " . implode(",\n    ", $values) . ",\n);");

        foreach ($flow->scopes as $scope => $description) {
            $scopeSource = $source->get('scopes')?->get((string) $scope) ?? $source;
            $constant = $this->context->names->resolve((string) $scope, NameKind::Constant, $scopeSource);

            if ($class->hasConstant($constant)) {
                throw new GenerationException("OAuth scopes collide as [{$constant}] at [{$scopeSource->location}]. Configure a naming callback for the scope.");
            }

            $member = $class->addConstant($constant, (string) $scope)->setPublic()->setType('string');

            if (($comment = Description::normalize($description)) !== null) {
                $member->addComment($comment);
            }
        }

        return new GeneratedType(
            ArtifactKind::OAuth,
            $namespace->getName() . '\\' . $name,
            'OAuth/' . $name . '.php',
            $namespace,
            $class,
            $source,
            methodOverrides: ['resolveBaseUrl', 'defaultOAuthConfig'],
        );
    }
}
