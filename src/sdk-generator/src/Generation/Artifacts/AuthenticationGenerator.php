<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Http\Auth\BasicAuthenticator;
use Hypervel\Saloon\Http\Auth\CertificateAuthenticator;
use Hypervel\Saloon\Http\Auth\CookieAuthenticator;
use Hypervel\Saloon\Http\Auth\DigestAuthenticator;
use Hypervel\Saloon\Http\Auth\HeaderAuthenticator;
use Hypervel\Saloon\Http\Auth\MultiAuthenticator;
use Hypervel\Saloon\Http\Auth\QueryAuthenticator;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledSecurityScheme;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\Imports;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpNamespace;
use Nette\PhpGenerator\PsrPrinter;
use SensitiveParameter;

use function array_keys;
use function count;
use function implode;
use function in_array;
use function ksort;
use function strtolower;

class AuthenticationGenerator
{
    /**
     * Share selected security declarations and naming without holding credentials.
     */
    public function __construct(private readonly GenerationContext $context)
    {
    }

    /**
     * Generate stateless factories without selecting one of the provider's alternatives.
     */
    public function generate(): ?GeneratedType
    {
        $namespace = new PhpNamespace($this->context->model->definition->package->namespace);
        $class = $namespace->addClass('Authentication');
        $methods = [];
        $printer = new PsrPrinter;

        foreach ($this->context->model->sources as $api) {
            $names = [];

            foreach ($api->security as $key => $scheme) {
                $name = $this->context->names->resolve($scheme->source->name, NameKind::Method, $scheme->source->rawSource->node, $scheme->name);
                $names[$key] = $name;
                $method = $this->scheme($scheme, $name, $namespace);

                if ($method !== null) {
                    $methods[] = [$method, $scheme->source->rawSource->node];
                }
            }

            foreach ($api->operations as $operation) {
                if ($operation->security->requirement === AuthRequirement::Public) {
                    continue;
                }

                foreach ($operation->security->alternatives as $alternative) {
                    if (count($alternative) < 2) {
                        continue;
                    }

                    $parameters = [];
                    foreach ($alternative as $scheme => $scopes) {
                        $parameters[$names[$scheme]] = $scheme;
                    }

                    if (count($parameters) !== count($alternative)) {
                        throw new GenerationException("Authentication schemes have colliding helper names at [{$operation->source->rawSource->node->location}]. Configure distinct scheme names.");
                    }

                    ksort($parameters, SORT_STRING);
                    // @phpstan-ignore property.nonObject (only the public requirement has no source, and it was skipped above)
                    $source = $operation->security->rawSource->node;
                    $name = $this->context->names->resolve(implode(' And ', array_keys($parameters)), NameKind::Method, $source);
                    $method = (new Method($name))->setPublic()->setStatic()->setReturnType(MultiAuthenticator::class);
                    $method->addComment('Combine all authenticators required by this security alternative.');
                    $namespace->addUse(Authenticator::class)->addUse(MultiAuthenticator::class)->addUse(SensitiveParameter::class);
                    $arguments = [];

                    foreach ($parameters as $parameter => $scheme) {
                        $parameter = $this->context->names->resolve($parameter, NameKind::Parameter, $source);

                        if (isset($arguments[$parameter])) {
                            throw new GenerationException("Authentication parameters collide at [{$source->location}]. Configure distinct scheme names.");
                        }

                        $arguments[$parameter] = '$' . $parameter;
                        $method->addParameter($parameter)->setType(Authenticator::class)->addAttribute(SensitiveParameter::class);
                        $method->addComment('@param Authenticator $' . $parameter . ' ' . Description::normalize('Authentication for ' . $scheme . '.'));
                    }

                    $method->setBody('return new MultiAuthenticator(' . implode(', ', $arguments) . ');');
                    $methods[] = [$method, $source];
                }
            }
        }

        if ($methods === []) {
            return null;
        }

        $registered = [];
        foreach ($methods as [$method, $source]) {
            $name = strtolower($method->getName());
            $signature = $printer->printMethod($method, $namespace);

            if (isset($registered[$name])) {
                if ($registered[$name][0] !== $signature) {
                    throw new GenerationException("Authentication helper [{$method->getName()}] conflicts at [{$registered[$name][1]->location}] and [{$source->location}]. Configure distinct scheme names.");
                }

                continue;
            }

            $registered[$name] = [$signature, $source];
            $class->addMember($method);
        }

        return new GeneratedType(ArtifactKind::Authentication, $namespace->getName() . '\Authentication', 'Authentication.php', $namespace, $class, $methods[0][1]);
    }

    /**
     * Use existing Saloon authenticators for known credential formats.
     */
    private function scheme(CompiledSecurityScheme $configured, string $name, PhpNamespace $namespace): ?Method
    {
        $scheme = $configured->source;

        $authenticator = $configured->authenticator;

        if ($authenticator === null) {
            return null;
        }

        $method = (new Method($name))->setPublic()->setStatic()->setReturnType($authenticator);
        $method->addComment('Create the authenticator.');

        if (($description = Description::normalize($scheme->description)) !== null) {
            $method->addComment("\n" . $description);
        }
        $namespace->addUse(SensitiveParameter::class);
        $class = Imports::add($namespace, $authenticator);

        if (in_array($authenticator, [BasicAuthenticator::class, DigestAuthenticator::class], true)) {
            $method->addParameter('username')->setType('string');
            $method->addParameter('password')->setType('string')->addAttribute(SensitiveParameter::class);
            $arguments = '$username, $password';
        } elseif ($authenticator === CertificateAuthenticator::class) {
            $method->addParameter('path')->setType('string');
            $method->addParameter('password', null)->setType('?string')->addAttribute(SensitiveParameter::class);
            $arguments = '$path, $password';
        } else {
            $method->addParameter('token')->setType('string')->addAttribute(SensitiveParameter::class);
            $parameter = ValueRenderer::literal($scheme->parameter);
            $arguments = match ($authenticator) {
                HeaderAuthenticator::class => '$token, ' . $parameter,
                QueryAuthenticator::class, CookieAuthenticator::class => $parameter . ', $token',
                default => '$token',
            };
        }

        $method->setBody("return new {$class}({$arguments});");

        return $method;
    }
}
